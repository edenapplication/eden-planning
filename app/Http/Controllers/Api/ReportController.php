<?php

namespace App\Http\Controllers\Api;

use App\Models\Report;
use App\Services\AuditService;
use App\Services\ReportExportService;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Chaque rapport n'est visible que par son auteur : tout autre accès répond « introuvable ». */
class ReportController extends ApiController
{
    public function __construct(
        private ReportService $reports,
        private ReportExportService $exports,
        private AuditService $audit,
    ) {
    }

    public function options(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->options($request->user())]);
    }

    public function index(Request $request): JsonResponse
    {
        $rows = Report::where('user_id', $request->user()->id)
            ->orderByDesc('id')->limit(100)
            ->get(['id', 'title', 'period_from', 'period_to', 'status', 'created_at'])
            ->map(fn (Report $r) => [
                'id' => $r->id,
                'title' => $r->title,
                'period_from' => $r->period_from->toDateString(),
                'period_to' => $r->period_to->toDateString(),
                'status' => $r->status,
                'created_at' => $this->presenter()->iso($r->created_at),
            ])->all();

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        $report = $this->reports->generate($request->user(), $request->only([
            'template_id', 'title', 'from', 'to', 'user_ids', 'category_id', 'exclude_personal', 'include_titles', 'anonymize',
        ]));

        return response()->json(['data' => $this->payload($report)], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->payload($this->owned($request, $id))]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $report = $this->reports->update($request->user(), $this->owned($request, $id), $request->only(['title', 'status', 'sections']));

        return response()->json(['data' => $this->payload($report)]);
    }

    public function regenerate(Request $request, int $id, string $key): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:300']]);

        $report = $this->reports->regenerateSection($request->user(), $this->owned($request, $id), $key, $data['note'] ?? null);

        return response()->json(['data' => $this->payload($report)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->reports->destroy($request->user(), $this->owned($request, $id));

        return response()->json(['data' => ['ok' => true]]);
    }

    public function docx(Request $request, int $id): Response
    {
        $report = $this->owned($request, $id);
        $path = $this->exports->docx($report);

        $this->audit->log('report.exported', $report, ['format' => 'docx'], $request->user());

        return response()
            ->download($path, $this->filename($report, 'docx'), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])
            ->deleteFileAfterSend(true);
    }

    public function pdf(Request $request, int $id): Response
    {
        $report = $this->owned($request, $id);
        $content = $this->exports->pdf($report);

        $this->audit->log('report.exported', $report, ['format' => 'pdf'], $request->user());

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $this->filename($report, 'pdf') . '"',
        ]);
    }

    private function owned(Request $request, int $id): Report
    {
        return Report::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function filename(Report $report, string $ext): string
    {
        return "rapport_{$report->period_from->toDateString()}_{$report->period_to->toDateString()}.{$ext}";
    }

    private function payload(Report $r): array
    {
        return [
            'id' => $r->id,
            'title' => $r->title,
            'status' => $r->status,
            'period_from' => $r->period_from->toDateString(),
            'period_to' => $r->period_to->toDateString(),
            'ai_model' => $r->ai_model,
            'generated_at' => $this->presenter()->iso($r->generated_at),
            'content' => $r->content,
        ];
    }
}