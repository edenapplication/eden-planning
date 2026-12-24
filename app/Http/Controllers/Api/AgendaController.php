<?php

namespace App\Http\Controllers\Api;

use App\Services\EventQueryService;
use App\Services\TaskQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AgendaController extends ApiController
{
    public function index(Request $request, TaskQueryService $queries, EventQueryService $events): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date'],
            'user_ids' => ['nullable', 'array', 'max:20'],
            'user_ids.*' => ['integer'],
            'include_closed' => ['nullable', 'boolean'],
        ]);

        $from = $this->parseDate($data['from']);
        $to = $this->parseDate($data['to'], true);

        if ($to <= $from) {
            throw ValidationException::withMessages(['to' => 'La fin doit être après le début.']);
        }
        if ($from->diffInDays($to) > 62) {
            throw ValidationException::withMessages(['to' => 'La période ne peut pas dépasser 62 jours.']);
        }

        $viewer = $request->user();
        $ids = array_map('intval', $data['user_ids'] ?? []);

        $payload = $queries->agenda($viewer, $from, $to, $ids, $request->boolean('include_closed'));
        $payload['events'] = $events->agenda($viewer, $from, $to, $ids);

        return response()->json(['data' => $payload]);
    }
}