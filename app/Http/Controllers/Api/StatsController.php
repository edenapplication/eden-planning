<?php

namespace App\Http\Controllers\Api;

use App\Services\AuditService;
use App\Services\StatsExportService;
use App\Services\StatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class StatsController extends ApiController
{
    public function __construct(
        private StatsService $stats,
        private StatsExportService $exports,
        private AuditService $audit,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->compute($request)]);
    }

    public function xlsx(Request $request): Response
    {
        $stats = $this->compute($request);
        $path = $this->exports->xlsx($stats);

        $this->audit->log('stats.exported', null, ['format' => 'xlsx', 'from' => $stats['period']['from_date'], 'to' => $stats['period']['to_date']], $request->user());

        return response()
            ->download($path, $this->filename($stats, 'xlsx'), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->deleteFileAfterSend(true);
    }

    public function pdf(Request $request): Response
    {
        $stats = $this->compute($request);
        $content = $this->exports->pdf($stats);

        $this->audit->log('stats.exported', null, ['format' => 'pdf', 'from' => $stats['period']['from_date'], 'to' => $stats['period']['to_date']], $request->user());

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $this->filename($stats, 'pdf') . '"',
        ]);
    }

    private function compute(Request $request): array
    {
        $v = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'user_ids' => ['nullable', 'array', 'max:200'],
            'user_ids.*' => ['integer'],
            'category_id' => ['nullable', 'integer', 'exists:task_categories,id'],
            'exclude_personal' => ['nullable', 'boolean'],
        ]);

        $from = $this->parseDate($v['from']);
        $to = $this->parseDate($v['to'], true); // la date de fin est incluse

        if ($to <= $from) {
            throw ValidationException::withMessages(['to' => 'La fin doit être après le début.']);
        }

        if ($to->getTimestamp() - $from->getTimestamp() > 367 * 86400) {
            throw ValidationException::withMessages(['to' => 'La période ne peut pas dépasser un an.']);
        }

        return $this->stats->compute($request->user(), [
            'from' => $from,
            'to' => $to,
            'user_ids' => array_map('intval', $v['user_ids'] ?? []),
            'category_id' => isset($v['category_id']) ? (int) $v['category_id'] : null,
            'exclude_personal' => $request->boolean('exclude_personal'),
        ]);
    }

    private function filename(array $stats, string $ext): string
    {
        return "statistiques_{$stats['period']['from_date']}_{$stats['period']['to_date']}.{$ext}";
    }
}