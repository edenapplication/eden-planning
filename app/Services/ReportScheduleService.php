<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Exceptions\BusinessRuleException;
use App\Models\ReportSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Throwable;

/** Rapport mensuel automatique : mois précédent, le jour choisi à 7 h (heure de Douala). */
class ReportScheduleService
{
    private const RUN_HOUR = 7;

    private const MAX_FAILURES = 5;

    public function __construct(
        private ReportService $reports,
        private PlanningService $planning,
        private NotificationService $notifications,
        private AuditService $audit,
    ) {
    }

    // ---------------------------------------------------------------- Calendrier

    private function localNow(): CarbonImmutable
    {
        return CarbonImmutable::now($this->planning->timezone());
    }

    /** Mois précédent, au format AAAA-MM. */
    private function periodKey(CarbonImmutable $local): string
    {
        return $local->startOfMonth()->subMonth()->format('Y-m');
    }

    private function dueAt(CarbonImmutable $local, int $day): CarbonImmutable
    {
        return $local->startOfMonth()->addDays(max(1, min(28, $day)) - 1)->setTime(self::RUN_HOUR, 0);
    }

    private function label(string $key): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $key)->locale('fr')->translatedFormat('F Y');
    }

    private function isDue(ReportSchedule $s, ?CarbonImmutable $local = null): bool
    {
        $local ??= $this->localNow();

        return $s->enabled
            && $local >= $this->dueAt($local, $s->day_of_month)
            && $s->last_period !== $this->periodKey($local);
    }

    private function options(?ReportSchedule $s): array
    {
        return array_merge(
            ['include_titles' => true, 'anonymize' => true, 'exclude_personal' => false, 'category_id' => null],
            (array) ($s?->options ?? []),
        );
    }

    // ---------------------------------------------------------------- Lecture et enregistrement

    public function describe(User $user): array
    {
        $s = ReportSchedule::where('user_id', $user->id)->first();
        $local = $this->localNow();
        $enabled = (bool) ($s?->enabled);
        $day = (int) ($s?->day_of_month ?? 1);
        $dueNow = $s ? $this->isDue($s, $local) : false;

        $next = null;

        if ($enabled && ! $dueNow) {
            $thisMonth = $this->dueAt($local, $day);
            $next = $local < $thisMonth ? $thisMonth : $this->dueAt($local->startOfMonth()->addMonth(), $day);
        }

        return [
            'enabled' => $enabled,
            'day_of_month' => $day,
            'template_id' => $s?->template_id,
            'options' => $this->options($s),
            'last_period_label' => $s?->last_period ? $this->label($s->last_period) : null,
            'last_report_id' => $s?->last_report_id,
            'last_run_at' => $s?->last_run_at ? $s->last_run_at->copy()->utc()->format('Y-m-d\TH:i:s\Z') : null,
            'last_error' => $s?->last_error,
            'due_now' => $dueNow,
            'next_run_date' => $next?->format('Y-m-d'),
            'next_period_label' => $next ? $this->label($this->periodKey($next)) : null,
        ];
    }

    public function save(User $user, array $input): ReportSchedule
    {
        $v = Validator::make($input, [
            'enabled' => ['required', 'boolean'],
            'day_of_month' => ['required', 'integer', 'between:1,28'],
            'template_id' => ['nullable', 'integer', 'exists:report_templates,id'],
            'options' => ['nullable', 'array'],
            'options.include_titles' => ['nullable', 'boolean'],
            'options.anonymize' => ['nullable', 'boolean'],
            'options.exclude_personal' => ['nullable', 'boolean'],
            'options.category_id' => ['nullable', 'integer', 'exists:task_categories,id'],
        ])->validate();

        $existing = ReportSchedule::where('user_id', $user->id)->first();
        $local = $this->localNow();
        $enabled = (bool) $v['enabled'];
        $day = (int) $v['day_of_month'];
        $lastPeriod = $existing?->last_period;

        // À l'activation ou au changement de jour, on ne rattrape pas un cycle déjà passé ce mois-ci
        $changed = ! $existing || ! $existing->enabled || $existing->day_of_month !== $day;

        if ($enabled && $changed && $local >= $this->dueAt($local, $day)) {
            $lastPeriod = $this->periodKey($local);
        }

        $o = (array) ($v['options'] ?? []);

        $schedule = ReportSchedule::updateOrCreate(['user_id' => $user->id], [
            'enabled' => $enabled,
            'day_of_month' => $day,
            'template_id' => $v['template_id'] ?? null,
            'options' => [
                'include_titles' => (bool) ($o['include_titles'] ?? true),
                'anonymize' => (bool) ($o['anonymize'] ?? true),
                'exclude_personal' => (bool) ($o['exclude_personal'] ?? false),
                'category_id' => isset($o['category_id']) ? (int) $o['category_id'] : null,
            ],
            'last_period' => $lastPeriod,
            'failures' => $enabled ? ($existing?->failures ?? 0) : 0,
        ]);

        $this->audit->log('report.scheduled', $schedule, ['enabled' => $enabled, 'day' => $day], $user);

        return $schedule;
    }

    // ---------------------------------------------------------------- Exécution (planificateur)

    /** @return array{generated: int, empty: int, retry: int, failed: int} */
    public function runDue(): array
    {
        $result = ['generated' => 0, 'empty' => 0, 'retry' => 0, 'failed' => 0];

        ReportSchedule::where('enabled', true)->with('user')->orderBy('id')->each(function (ReportSchedule $s) use (&$result) {
            if (! $s->user || ! $s->user->isActive()) {
                $s->update(['enabled' => false]);

                return;
            }

            if (! $this->isDue($s)) {
                return;
            }

            $result[$this->runFor($s)]++;
        });

        return $result;
    }

    /** @return string generated | empty | retry | failed */
    private function runFor(ReportSchedule $s): string
    {
        $user = $s->user;
        $key = $this->periodKey($this->localNow());
        $first = CarbonImmutable::createFromFormat('!Y-m', $key, $this->planning->timezone());
        $label = $first->locale('fr')->translatedFormat('F Y');
        $o = $this->options($s);

        try {
            $report = $this->reports->generate($user, [
                'template_id' => $s->template_id,
                'title' => 'Rapport mensuel — ' . $label,
                'from' => $first->format('Y-m-d'),
                'to' => $first->endOfMonth()->format('Y-m-d'),
                'category_id' => $o['category_id'],
                'exclude_personal' => $o['exclude_personal'],
                'include_titles' => $o['include_titles'],
                'anonymize' => $o['anonymize'],
            ]);
        } catch (BusinessRuleException $e) {
            if ($e->errorCode === 'report_quota_reached') {
                return 'retry'; // on réessaiera au prochain passage
            }

            if ($e->errorCode === 'report_no_data') {
                $s->update(['last_period' => $key, 'last_run_at' => now(), 'failures' => 0, 'last_error' => 'Aucune tâche sur la période : pas de rapport.']);

                $this->notifications->notify(
                    $user,
                    NotificationType::ReportReady,
                    'Rapport mensuel',
                    "Aucune tâche n'avait d'échéance en {$label} : aucun rapport n'a été généré.",
                    null,
                    [],
                    "report_empty:{$s->id}:{$key}",
                );

                return 'empty';
            }

            return $this->fail($s, $key, $label, $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->fail($s, $key, $label, 'Erreur technique pendant la génération.');
        }

        $content = $report->content;
        $content['meta']['automatic'] = true;
        $report->update(['content' => $content]);

        $aiError = $content['meta']['ai_error'] ?? null;

        $s->update([
            'last_period' => $key,
            'last_report_id' => $report->id,
            'last_run_at' => now(),
            'failures' => 0,
            'last_error' => $aiError ? 'Rédaction automatique incomplète : ' . $aiError : null,
        ]);

        $this->notifications->notify(
            $user,
            NotificationType::ReportReady,
            'Rapport mensuel prêt',
            $aiError
                ? "Le rapport « {$report->title} » est prêt, mais la rédaction automatique est incomplète. Ouvrez-le pour régénérer les passages manquants."
                : "Le rapport « {$report->title} » est prêt. Relisez-le avant de le diffuser.",
            null,
            ['report_id' => $report->id],
            "report_ready:{$s->id}:{$key}",
        );

        return 'generated';
    }

    private function fail(ReportSchedule $s, string $key, string $label, string $message): string
    {
        $failures = $s->failures + 1;
        $giveUp = $failures >= self::MAX_FAILURES;

        $s->update([
            'failures' => $failures,
            'last_error' => $message,
            'last_run_at' => now(),
            'last_period' => $giveUp ? $key : $s->last_period,
        ]);

        if ($giveUp) {
            $this->notifications->notify(
                $s->user,
                NotificationType::ReportReady,
                'Rapport mensuel non généré',
                "Le rapport de {$label} n'a pas pu être généré après plusieurs essais : {$message} Vous pouvez le créer à la main depuis « Rapports ».",
                null,
                [],
                "report_failed:{$s->id}:{$key}",
            );

            return 'failed';
        }

        return 'retry';
    }
}