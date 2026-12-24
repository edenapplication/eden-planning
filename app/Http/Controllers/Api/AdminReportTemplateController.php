<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Models\ReportTemplate;
use App\Services\AuditService;
use App\Services\ReportTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminReportTemplateController extends ApiController
{
    /** Sources qui produisent un tableau (les autres n'alimentent que le texte). */
    private const TABLE_SOURCES = ['totals', 'by_user', 'by_category', 'highlights', 'delays', 'quality', 'upcoming'];

    private const SOURCE_LABELS = [
        'overview' => 'Vue d\'ensemble (tous les chiffres)',
        'totals' => 'Chiffres clés',
        'by_user' => 'Par collaborateur',
        'by_category' => 'Par catégorie',
        'highlights' => 'Tâches terminées marquantes',
        'delays' => 'Retards',
        'quality' => 'Évaluations',
        'upcoming' => 'À venir (14 jours)',
        'none' => 'Aucune donnée précise',
    ];

    private const MODE_LABELS = [
        'data' => 'Tableau seul',
        'ai' => 'Texte rédigé par l\'IA',
        'both' => 'Tableau + texte IA',
        'manual' => 'Texte écrit à la main',
    ];

    public function __construct(
        private ReportTemplateService $templates,
        private AuditService $audit,
    ) {
    }

    public function index(): JsonResponse
    {
        $this->templates->ensureDefault();

        return response()->json(['data' => [
            'templates' => ReportTemplate::orderByDesc('is_default')->orderBy('name')->get()->map(fn (ReportTemplate $t) => $this->row($t))->all(),
            'sources' => collect(self::SOURCE_LABELS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'modes' => collect(self::MODE_LABELS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'table_sources' => self::TABLE_SOURCES,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);

        $template = ReportTemplate::create([
            'name' => trim($data['name']),
            'description' => $this->clean($data['description'] ?? null),
            'sections' => $this->normalize($data['sections']),
            'is_default' => false,
            'created_by' => $request->user()->id,
        ]);

        $this->audit->log('admin.report_template_created', $template, ['name' => $template->name]);

        return response()->json(['data' => $this->row($template)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $template = ReportTemplate::findOrFail($id);
        $data = $this->validated($request, $template->id);

        $template->update([
            'name' => trim($data['name']),
            'description' => $this->clean($data['description'] ?? null),
            'sections' => $this->normalize($data['sections']),
        ]);

        $this->audit->log('admin.report_template_updated', $template, ['name' => $template->name]);

        return response()->json(['data' => $this->row($template->fresh())]);
    }

    public function destroy(int $id): JsonResponse
    {
        $template = ReportTemplate::findOrFail($id);

        if ($template->is_default) {
            throw BusinessRuleException::make(
                'default_template',
                'Le modèle par défaut ne peut pas être supprimé : choisissez d\'abord un autre modèle par défaut.',
                [],
                409,
            );
        }

        $name = $template->name;
        $template->delete();
        $this->audit->log('admin.report_template_deleted', null, ['name' => $name]);

        return response()->json(['data' => ['ok' => true]]);
    }

    public function setDefault(int $id): JsonResponse
    {
        $template = ReportTemplate::findOrFail($id);

        DB::transaction(function () use ($template) {
            ReportTemplate::where('is_default', true)->update(['is_default' => false]);
            $template->update(['is_default' => true]);
        });

        $this->audit->log('admin.report_template_default', $template, ['name' => $template->name]);

        return response()->json(['data' => ['ok' => true]]);
    }

    // ---------------------------------------------------------------- Utilitaires

    private function validated(Request $request, ?int $ignoreId): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:150', Rule::unique('report_templates', 'name')->ignore($ignoreId)],
            'description' => ['nullable', 'string', 'max:500'],
            'sections' => ['required', 'array', 'min:1', 'max:20'],
            'sections.*.key' => ['nullable', 'string', 'max:40'],
            'sections.*.title' => ['required', 'string', 'max:150'],
            'sections.*.source' => ['required', Rule::in(ReportTemplateService::SOURCES)],
            'sections.*.mode' => ['required', Rule::in(ReportTemplateService::MODES)],
            'sections.*.instruction' => ['nullable', 'string', 'max:1000'],
            'sections.*.enabled' => ['nullable', 'boolean'],
        ]);
    }

    /** Clés uniques, cohérence mode / source, au moins une section active. */
    private function normalize(array $sections): array
    {
        $out = [];
        $used = [];

        foreach (array_values($sections) as $i => $s) {
            $title = trim((string) $s['title']);
            $mode = $s['mode'];
            $source = $mode === 'manual' ? 'none' : $s['source'];

            if (in_array($mode, ['data', 'both'], true) && ! in_array($source, self::TABLE_SOURCES, true)) {
                throw ValidationException::withMessages([
                    "sections.{$i}.source" => "Section « {$title} » : choisissez une source de données avec tableau pour ce mode.",
                ]);
            }

            $key = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($s['key'] ?? '')));

            if ($key === '') {
                $key = (string) Str::of(Str::ascii($title))->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->limit(30, '');
            }

            $key = $key !== '' ? $key : 'section';
            $base = $key;
            $n = 2;

            while (isset($used[$key])) {
                $key = $base . '_' . $n++;
            }

            $used[$key] = true;

            $out[] = [
                'key' => $key,
                'title' => $title,
                'source' => $source,
                'mode' => $mode,
                'instruction' => in_array($mode, ['ai', 'both'], true) ? trim((string) ($s['instruction'] ?? '')) : '',
                'enabled' => (bool) ($s['enabled'] ?? true),
            ];
        }

        if (! collect($out)->contains(fn (array $s) => $s['enabled'])) {
            throw ValidationException::withMessages(['sections' => 'Activez au moins une section.']);
        }

        return $out;
    }

    private function row(ReportTemplate $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'description' => $t->description,
            'is_default' => (bool) $t->is_default,
            'sections' => collect((array) $t->sections)->map(fn (array $s) => [
                'key' => $s['key'] ?? null,
                'title' => $s['title'] ?? '',
                'source' => $s['source'] ?? 'none',
                'mode' => $s['mode'] ?? 'ai',
                'instruction' => $s['instruction'] ?? '',
                'enabled' => ($s['enabled'] ?? true) !== false,
            ])->values()->all(),
        ];
    }

    private function clean(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}