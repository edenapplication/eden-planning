<?php

namespace App\Http\Controllers\Api;

use App\Models\TaskRecurrenceRule;
use App\Services\RecurrenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecurrenceController extends ApiController
{
    /** Arrête la série et annule les occurrences futures pas encore démarrées. */
    public function end(Request $request, int $id, RecurrenceService $recurrences): JsonResponse
    {
        $rule = TaskRecurrenceRule::findOrFail($id);

        abort_unless($rule->requester_id === $request->user()->id, 404);

        return response()->json(['data' => ['cancelled' => $recurrences->end($rule, $request->user())]]);
    }
}