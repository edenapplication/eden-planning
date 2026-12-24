<?php

namespace App\Http\Controllers\Api;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAuditController extends ApiController
{
    private const LABELS = [
        'auth.login' => 'Connexion',
        'auth.login_failed' => 'Échec de connexion',
        'auth.locked' => 'Compte verrouillé',
        'auth.password_changed' => 'Mot de passe modifié',
        'admin.user_created' => 'Compte créé',
        'admin.user_updated' => 'Compte modifié',
        'admin.password_reset' => 'Mot de passe réinitialisé',
        'admin.user_status' => 'Statut d\'un compte modifié',
        'admin.service_created' => 'Service créé',
        'admin.service_updated' => 'Service modifié',
        'admin.schedule_created' => 'Horaire créé',
        'admin.schedule_updated' => 'Horaire modifié',
        'admin.schedule_deleted' => 'Horaire supprimé',
        'admin.absence_created' => 'Absence enregistrée',
        'admin.absence_deleted' => 'Absence supprimée',
        'admin.holiday_created' => 'Jour férié ajouté',
        'admin.holiday_deleted' => 'Jour férié supprimé',
        'admin.category_created' => 'Catégorie créée',
        'admin.category_updated' => 'Catégorie modifiée',
        'admin.category_deleted' => 'Catégorie supprimée',
        'admin.settings_updated' => 'Paramètres modifiés',
        'admin.report_template_created' => 'Modèle de rapport créé',
        'admin.report_template_updated' => 'Modèle de rapport modifié',
        'admin.report_template_deleted' => 'Modèle de rapport supprimé',
        'admin.report_template_default' => 'Modèle de rapport par défaut changé',
        'event.created' => 'Événement créé',
        'event.updated' => 'Événement modifié',
        'event.cancelled' => 'Événement annulé',
        'stats.exported' => 'Export de statistiques',
        'report.generated' => 'Rapport généré',
        'report.deleted' => 'Rapport supprimé',
        'report.exported' => 'Rapport exporté',
        'report.scheduled' => 'Rapport mensuel automatique réglé',
    ];

    private const SUBJECTS = [
        'User' => 'Utilisateur', 'Task' => 'Tâche', 'Event' => 'Événement', 'Report' => 'Rapport',
        'ReportTemplate' => 'Modèle de rapport', 'ReportSchedule' => 'Rapport automatique', 'Service' => 'Service',
        'WorkSchedule' => 'Horaire', 'ScheduleException' => 'Absence', 'Holiday' => 'Jour férié', 'TaskCategory' => 'Catégorie',
    ];

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'family' => ['nullable', 'in:all,auth,admin,event,report'],
            'action' => ['nullable', 'string', 'max:80'],
            'actor_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $query = AuditLog::query()->with('actor:id,first_name,last_name');

        if (! empty($v['action'])) {
            $query->where('action', $v['action']);
        } elseif (! empty($v['family']) && $v['family'] !== 'all') {
            $prefixes = $v['family'] === 'report' ? ['report.', 'stats.'] : [$v['family'] . '.'];

            $query->where(function ($q) use ($prefixes) {
                foreach ($prefixes as $prefix) {
                    $q->orWhere('action', 'like', $prefix . '%');
                }
            });
        }

        if (! empty($v['actor_id'])) {
            $query->where('actor_id', (int) $v['actor_id']);
        }
        if (! empty($v['from'])) {
            $query->where('created_at', '>=', $this->parseDate($v['from']));
        }
        if (! empty($v['to'])) {
            $query->where('created_at', '<', $this->parseDate($v['to'], true));
        }

        $page = $query->orderByDesc('id')->paginate((int) ($v['per_page'] ?? 50));

        $rows = $page->getCollection()->map(function (AuditLog $l) {
            $type = $l->subject_type ? class_basename($l->subject_type) : null;

            return [
                'id' => $l->id,
                'action' => $l->action,
                'label' => self::LABELS[$l->action] ?? $l->action,
                'actor' => $l->actor ? ['id' => $l->actor->id, 'name' => $l->actor->full_name] : null,
                'subject' => $type ? (self::SUBJECTS[$type] ?? $type) . ' n° ' . $l->subject_id : null,
                'ip' => $l->ip_address,
                'metadata' => $this->redact($l->metadata),
                'created_at' => $this->presenter()->iso($l->created_at),
            ];
        })->all();

        $meta = [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ];

        if ($page->currentPage() === 1) {
            $meta['actions'] = AuditLog::query()->select('action')->distinct()->orderBy('action')->pluck('action')
                ->map(fn ($a) => ['value' => $a, 'label' => self::LABELS[$a] ?? $a])->all();

            $meta['actors'] = User::whereIn('id', AuditLog::query()->whereNotNull('actor_id')->distinct()->limit(300)->pluck('actor_id'))
                ->orderBy('last_name')->orderBy('first_name')->get()
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name])->all();
        }

        return response()->json(['data' => $rows, 'meta' => $meta]);
    }

    /** Masque toute valeur dont la clé évoque un secret. */
    private function redact(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $out = [];

        foreach ($value as $key => $item) {
            $out[$key] = is_string($key) && preg_match('/pass|token|secret|key/i', $key) ? '••••' : $this->redact($item);
        }

        return $out;
    }
}