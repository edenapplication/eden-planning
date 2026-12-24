<?php

namespace App\Http\Controllers\Api;

use App\Services\ReportScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportScheduleController extends ApiController
{
    public function __construct(private ReportScheduleService $schedules)
    {
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->schedules->describe($request->user())]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->schedules->save($request->user(), $request->only(['enabled', 'day_of_month', 'template_id', 'options']));

        return response()->json(['data' => $this->schedules->describe($request->user())]);
    }
}