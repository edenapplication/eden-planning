<?php

namespace App\Voice;

use App\Contracts\SpeechToText;
use App\Contracts\TaskExtractor;
use App\Enums\TaskPriority;
use App\Enums\TaskVisibility;
use App\Enums\VoiceStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\AiUsageLog;
use App\Models\Setting;
use App\Models\TaskCategory;
use App\Models\User;
use App\Models\VoiceTranscription;
use App\Services\HierarchyService;
use App\Services\PlanningService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class VoiceService
{
    /** Champ incertain → clés brutes de l'extraction qui peuvent le compléter. */
    private const FIELD_KEYS = [
        'assignee' => ['assignee_name'],
        'start_time' => ['date', 'start_time', 'end_time', 'duration_minutes'],
        'duration' => ['end_time', 'duration_minutes'],
        'due_time' => ['due_date', 'due_time'],
        'planning' => ['planning_mode', 'date', 'start_time', 'end_time', 'duration_minutes', 'due_date', 'due_time'],
        'shared_with' => ['shared_with'],
        'visibility' => ['confidential'],
        'recurrence' => ['recurrence_frequency', 'recurrence_weekdays', 'recurrence_until'],
    ];

    private const QUESTIONS = [
        'assignee' => 'À qui confier cette tâche ?',
        'planning' => 'Quand doit-elle être faite ? (jour et heure, ou échéance)',
        'start_time' => 'À quelle heure ?',
        'duration' => 'Combien de temps, ou jusqu\'à quelle heure ?',
        'due_time' => 'Pour quelle heure est l\'échéance ?',
        'shared_with' => 'Avec qui la partager ?',
        'visibility' => 'Rendre la tâche confidentielle pour la partager ?',
        'recurrence' => 'À quel rythme se répète-t-elle ?',
    ];

    public function __construct(
        private SpeechToText $stt,
        private TaskExtractor $extractor,
        private AssigneeResolver $resolver,
        private HierarchyService $hierarchy,
        private PlanningService $planning,
    ) {
    }

    /** Audio → transcription → champs extraits. L'audio n'est jamais conservé. */
    public function processAudio(User $user, UploadedFile $audio, ?string $language = null): array
    {
        $voice = VoiceTranscription::create([
            'user_id' => $user->id,
            'purpose' => 'task_creation',
            'status' => VoiceStatus::Pending,
            'stt_provider' => config('voice.stt.provider'),
            'llm_provider' => config('voice.llm.provider'),
        ]);

        $result = $this->transcribeUpload($user, $voice, $audio, $language);

        $voice->update([
            'transcript' => $result->text,
            'language' => $result->language ?? $language,
            'audio_seconds' => (int) round($result->duration),
            'status' => VoiceStatus::Transcribed,
        ]);

        return $this->extractFromText($user, $voice, $result->text);
    }

    /** Texte (dicté ou corrigé par l'utilisateur) → champs extraits. */
    public function extractFromText(User $user, VoiceTranscription $voice, string $text): array
    {
        $text = trim($text);

        try {
            $raw = $this->extractRaw($user, $text);
        } catch (BusinessRuleException $e) {
            // La transcription reste utilisable : l'utilisateur complète à la main
            $voice->update(['status' => VoiceStatus::Transcribed, 'error_code' => $e->errorCode, 'final_text' => $text]);

            $uncertain = ['assignee', 'planning'];

            return [
                'id' => $voice->id,
                'transcript' => $voice->transcript,
                'final_text' => $text,
                'payload' => ['title' => Str::limit($text, 80, ''), 'description' => $text],
                'uncertain_fields' => $uncertain,
                'questions' => $this->questions($uncertain),
                'assignee' => ['status' => 'none', 'user_id' => null, 'candidates' => []],
                'hints' => [],
                'extraction_failed' => true,
                'message' => $e->getMessage(),
            ];
        }

        $built = $this->buildPayload($user, $text, $raw);

        $voice->update([
            'status' => VoiceStatus::Extracted,
            'final_text' => $text,
            'extracted' => ['raw' => $raw, 'payload' => $built['payload']],
            'uncertain_fields' => $built['uncertain'],
            'error_code' => null,
        ]);

        return $this->response($voice, $built);
    }

    /**
     * Complément (voix ou texte) pour les informations manquantes.
     * Fusion limitée aux champs encore incertains ; le complément est ajouté au texte conservé.
     */
    public function complete(
        User $user,
        VoiceTranscription $voice,
        ?UploadedFile $audio,
        ?string $text,
        ?string $language = null,
    ): array {
        $previous = $voice->extracted['raw'] ?? null;

        if (! is_array($previous)) {
            throw BusinessRuleException::make('nothing_to_complete', 'Cette dictée n\'a rien à compléter.');
        }

        $addition = $audio
            ? $this->transcribeUpload($user, $voice, $audio, $language)->text
            : trim((string) $text);

        if ($addition === '') {
            throw BusinessRuleException::make('empty_complement', 'Aucun complément reçu.');
        }

        $newRaw = $this->extractRaw($user, $addition);
        $merged = $this->mergeRaw($previous, $newRaw, $voice->uncertain_fields ?? []);

        $original = (string) ($voice->final_text ?: $voice->transcript);
        $built = $this->buildPayload($user, $original, $merged);

        $voice->update([
            'final_text' => $original . "\n[Complément] " . $addition,
            'extracted' => ['raw' => $merged, 'payload' => $built['payload']],
            'uncertain_fields' => $built['uncertain'],
        ]);

        return $this->response($voice, $built);
    }

    private function extractRaw(User $user, string $text): array
    {
        try {
            $raw = $this->extractor->extract($text, [
                'now' => CarbonImmutable::now($this->planning->timezone()),
                'categories' => TaskCategory::orderBy('name')->pluck('name')->all(),
            ]);
        } catch (BusinessRuleException $e) {
            $this->logUsage($user, 'extraction', 0, false);

            throw $e;
        }

        $this->logUsage($user, 'extraction', 0, true);

        return $raw;
    }

    /** Ne remplace que les champs incertains, et seulement par des valeurs réellement dites. */
    private function mergeRaw(array $previous, array $new, array $uncertain): array
    {
        $merged = $previous;

        foreach ($uncertain as $field) {
            foreach (self::FIELD_KEYS[$field] ?? [] as $key) {
                $value = $new[$key] ?? null;

                if ($value === null || $value === [] || $value === '' || $value === false) {
                    continue;
                }

                $merged[$key] = $value;
            }
        }

        return $merged;
    }

    /** Sortie du modèle → payload validé pour TaskCreationService. Tout doute est signalé. */
    private function buildPayload(User $user, string $text, array $raw): array
    {
        $uncertain = [];
        $hints = [];

        $payload = [
            'title' => Str::limit(trim((string) ($raw['title'] ?? '')) ?: $text, 80, ''),
            'description' => $this->clean($raw['description'] ?? null),
            'location' => $this->clean($raw['location'] ?? null),
            'client_reference' => $this->clean($raw['client_reference'] ?? null),
            'priority' => in_array($raw['priority'] ?? null, array_column(TaskPriority::cases(), 'value'), true)
                ? $raw['priority']
                : TaskPriority::Normal->value,
            'visibility' => ! empty($raw['confidential']) ? TaskVisibility::Confidential->value : TaskVisibility::Normal->value,
            'category_id' => $this->matchCategory($raw['category'] ?? null),
            'source' => 'voice',
        ];

        // Collaborateur : résolu côté serveur
        $assignee = $this->resolver->resolve($user, $raw['assignee_name'] ?? null);

        if (in_array($assignee['status'], ['resolved', 'self'], true)) {
            $payload['assignee_id'] = $assignee['user_id'];
        } else {
            $uncertain[] = 'assignee';
        }

        // Partage : seulement pour une tâche confidentielle
        $sharedNames = array_values(array_filter(
            (array) ($raw['shared_with'] ?? []),
            fn ($n) => is_string($n) && trim($n) !== ''
        ));

        if ($sharedNames !== []) {
            if (! empty($raw['confidential'])) {
                $shared = $this->resolver->resolveMany($user, $sharedNames);

                if ($shared['ids'] !== []) {
                    $payload['shared_with'] = $shared['ids'];
                }

                if ($shared['pending'] !== []) {
                    $hints['shared_pending'] = $shared['pending'];
                    $uncertain[] = 'shared_with';
                }
            } else {
                // Partage dicté sans « confidentiel » : on demande, on ne devine pas
                $hints['shared_names'] = $sharedNames;
                $uncertain[] = 'visibility';
            }
        }

        // Planning
        $date = $this->validDate($raw['date'] ?? null);
        $start = $this->validTime($raw['start_time'] ?? null);
        $end = $this->validTime($raw['end_time'] ?? null);
        $dueDate = $this->validDate($raw['due_date'] ?? null);
        $dueTime = $this->validTime($raw['due_time'] ?? null);
        $duration = isset($raw['duration_minutes']) && is_numeric($raw['duration_minutes']) && $raw['duration_minutes'] > 0
            ? (int) $raw['duration_minutes'] : null;

        $frequency = in_array($raw['recurrence_frequency'] ?? null, ['daily', 'weekly', 'biweekly', 'monthly', 'selected_weekdays'], true)
            ? $raw['recurrence_frequency'] : null;
        $weekdays = collect((array) ($raw['recurrence_weekdays'] ?? []))
            ->map(fn ($d) => is_numeric($d) ? (int) $d : null)
            ->filter(fn ($d) => $d !== null && $d >= 1 && $d <= 7)
            ->unique()->sort()->values()->all();
        $until = $this->validDate($raw['recurrence_until'] ?? null);

        $isRecurring = false;

        if ($frequency !== null) {
            $isRecurring = true;

            if ($frequency === 'weekly' && count($weekdays) > 1) {
                $frequency = 'selected_weekdays';
            }

            if ($frequency === 'selected_weekdays' && $weekdays === []) {
                $uncertain[] = 'recurrence';
            }

            $minutes = $duration ?? $this->minutes($start, $end);
            $startsOn = $date ?? $this->firstOccurrenceDate($frequency, $weekdays);

            if (! $start) {
                $uncertain[] = 'start_time';
            }
            if (! $minutes) {
                $uncertain[] = 'duration';
            }
            if (! $startsOn && ! in_array('recurrence', $uncertain, true)) {
                $uncertain[] = 'planning';
            }

            $recurrence = array_filter([
                'frequency' => $frequency,
                'weekdays' => $weekdays,
                'starts_on' => $startsOn,
                'ends_on' => $until,
                'start_time' => $start,
                'duration_minutes' => $minutes,
            ], fn ($v) => $v !== null && $v !== []);

            if ($start && $minutes && $startsOn && ! in_array('recurrence', $uncertain, true)) {
                $payload['planning_mode'] = 'fixed_slot';
                $payload['planned_start_at'] = "{$startsOn} {$start}";
                $payload['duration_minutes'] = $minutes;
                $payload['recurrence'] = $recurrence;
            } else {
                $hints['recurrence'] = $recurrence;
            }
        } elseif ($date && $start) {
            $payload['planning_mode'] = 'fixed_slot';
            $payload['planned_start_at'] = "{$date} {$start}";

            if ($end) {
                $payload['planned_end_at'] = "{$date} {$end}";
            } elseif ($duration) {
                $payload['duration_minutes'] = $duration;
            } else {
                $uncertain[] = 'duration';
            }
        } elseif ($dueDate) {
            $payload['planning_mode'] = 'deadline';

            if ($dueTime) {
                $payload['due_at'] = "{$dueDate} {$dueTime}";
            } else {
                $hints['due_date'] = $dueDate;
                $uncertain[] = 'due_time';
            }
        } elseif ($date) {
            // « demain matin » : jour connu, heure à préciser
            $payload['planning_mode'] = 'fixed_slot';
            $hints['date'] = $date;
            $hints['duration_minutes'] = $duration;
            $uncertain[] = 'start_time';
        } else {
            $uncertain[] = 'planning';
        }

        // Un créneau déjà passé est écarté et signalé (les séries gèrent cela occurrence par occurrence)
        if (! $isRecurring && ! empty($payload['planned_start_at'])
            && $this->planning->parse($payload['planned_start_at']) < CarbonImmutable::now('UTC')->subMinutes(5)) {
            $hints['date'] = $date;
            unset($payload['planned_start_at'], $payload['planned_end_at'], $payload['duration_minutes']);
            $uncertain[] = 'start_time';
        }

        return [
            'payload' => array_filter($payload, fn ($v) => $v !== null && $v !== ''),
            'uncertain' => array_values(array_unique($uncertain)),
            'assignee' => $assignee,
            'hints' => array_filter($hints, fn ($v) => $v !== null),
        ];
    }

    private function response(VoiceTranscription $voice, array $built): array
    {
        return [
            'id' => $voice->id,
            'transcript' => $voice->transcript,
            'final_text' => $voice->final_text,
            'payload' => $built['payload'],
            'uncertain_fields' => $built['uncertain'],
            'questions' => $this->questions($built['uncertain']),
            'assignee' => $built['assignee'],
            'hints' => $built['hints'],
            'extraction_failed' => false,
        ];
    }

    private function questions(array $uncertain): array
    {
        return array_intersect_key(self::QUESTIONS, array_flip($uncertain));
    }

    private function transcribeUpload(User $user, VoiceTranscription $voice, UploadedFile $audio, ?string $language): TranscriptionResult
    {
        $this->assertQuota($user);

        $languages = Setting::get('voice_languages', ['fr', 'en']);
        $language = in_array($language, $languages, true) ? $language : ($languages[0] ?? 'fr');
        $maxSeconds = (int) Setting::get('voice_max_seconds', 60);

        $extension = preg_replace('/[^a-z0-9]/', '', Str::lower($audio->getClientOriginalExtension() ?: $audio->extension() ?: 'webm')) ?: 'webm';
        $stored = $audio->storeAs('voice-tmp', Str::uuid() . '.' . $extension, 'local');
        $path = Storage::disk('local')->path($stored);

        try {
            $result = $this->stt->transcribe($path, $language, $this->sttPrompt($user), $maxSeconds);
        } catch (BusinessRuleException $e) {
            $this->logUsage($user, 'stt', 0, false);

            if ($voice->status === VoiceStatus::Pending) {
                $voice->update(['status' => VoiceStatus::Failed, 'error_code' => $e->errorCode]);
            }

            throw $e;
        } finally {
            Storage::disk('local')->delete($stored); // l'audio est supprimé dans tous les cas
        }

        $this->logUsage($user, 'stt', (int) round($result->duration), true);

        if ($result->text === '') {
            if ($voice->status === VoiceStatus::Pending) {
                $voice->update(['status' => VoiceStatus::Failed, 'error_code' => 'empty_transcript']);
            }

            throw BusinessRuleException::make('empty_transcript', 'Rien n\'a été compris. Réessayez en parlant plus près du micro.');
        }

        return $result;
    }

    private function assertQuota(User $user): void
    {
        $quota = (int) Setting::get('voice_daily_quota', 30);
        $startOfDay = CarbonImmutable::now($this->planning->timezone())->startOfDay()->utc();

        $used = AiUsageLog::where('user_id', $user->id)
            ->where('kind', 'stt')
            ->where('created_at', '>=', $startOfDay)
            ->count();

        if ($used >= $quota) {
            throw BusinessRuleException::make(
                'voice_quota_reached',
                'Quota de dictées atteint pour aujourd\'hui. Utilisez le formulaire.',
                ['quota' => $quota],
                429,
            );
        }
    }

    private function logUsage(User $user, string $kind, int $units, bool $success): void
    {
        AiUsageLog::create([
            'user_id' => $user->id,
            'kind' => $kind,
            'provider' => $kind === 'stt' ? config('voice.stt.provider') : config('voice.llm.provider'),
            'model' => $kind === 'stt' ? null : config('voice.llm.model'),
            'units' => $units,
            'success' => $success,
        ]);
    }

    /** Aide la reconnaissance des noms propres de l'entreprise. */
    private function sttPrompt(User $user): string
    {
        $names = $this->hierarchy->assignableUsers($user)
            ->limit(40)->pluck('first_name')->unique()->implode(', ');

        return trim("Collaborateurs : {$names}. Vocabulaire : dossier foncier, titre foncier, Eden Group, Yaoundé, Douala.");
    }

    private function matchCategory(?string $name): ?int
    {
        $name = trim((string) $name);

        if ($name === '') {
            return null;
        }

        $wanted = Str::lower(Str::ascii($name));

        return TaskCategory::all()->first(
            fn (TaskCategory $c) => Str::lower(Str::ascii($c->name)) === $wanted
        )?->id;
    }

    private function firstOccurrenceDate(string $frequency, array $weekdays): ?string
    {
        $today = CarbonImmutable::now($this->planning->timezone())->startOfDay();

        if ($weekdays !== []) {
            for ($i = 0; $i < 8; $i++) {
                $candidate = $today->addDays($i);

                if (in_array($candidate->dayOfWeekIso, $weekdays, true)) {
                    return $candidate->toDateString();
                }
            }
        }

        return $frequency === 'daily' ? $today->toDateString() : null;
    }

    private function minutes(?string $start, ?string $end): ?int
    {
        if (! $start || ! $end) {
            return null;
        }

        [$h1, $m1] = array_map('intval', explode(':', $start));
        [$h2, $m2] = array_map('intval', explode(':', $end));
        $diff = ($h2 * 60 + $m2) - ($h1 * 60 + $m1);

        return $diff > 0 ? $diff : null;
    }

    private function clean(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function validDate(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)->toDateString() === $value ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function validTime(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : null;
    }
}