<?php

namespace App\Http\Controllers;

use App\Enums\VoiceStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Task;
use App\Models\VoiceTranscription;
use App\Services\RecurrenceService;
use App\Services\TaskCreationService;
use App\Voice\VoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class VoiceController extends Controller
{
    /** Seuls ces champs de tâche sont acceptés depuis le client. */
    private const TASK_FIELDS = [
        'title', 'description', 'assignee_id', 'category_id', 'location', 'client_reference',
        'planning_mode', 'planned_start_at', 'planned_end_at', 'duration_minutes', 'due_at',
        'estimated_minutes_requester', 'priority', 'visibility', 'shared_with',
    ];

    public function __construct(
        private VoiceService $voice,
        private TaskCreationService $tasks,
        private RecurrenceService $recurrences,
    ) {
    }

    public function page(): View
    {
        return view('voice-test');
    }

    public function transcribe(Request $request): JsonResponse
    {
        Gate::authorize('create', Task::class);

        $data = $request->validate([
            'audio' => ['required', 'file', 'max:10240'], // 10 Mo
            'language' => ['nullable', 'string', 'in:fr,en'],
        ]);

        return response()->json($this->voice->processAudio($request->user(), $data['audio'], $data['language'] ?? null));
    }

    /** Nouvelle extraction après correction du texte par l'utilisateur. */
    public function reextract(Request $request, int $voice): JsonResponse
    {
        $record = $this->owned($request, $voice);
        $data = $request->validate(['text' => ['required', 'string', 'min:3', 'max:3000']]);

        return response()->json($this->voice->extractFromText($request->user(), $record, $data['text']));
    }

    /** Réponse (voix ou texte) aux informations manquantes. */
    public function complete(Request $request, int $voice): JsonResponse
    {
        $record = $this->owned($request, $voice);

        $data = $request->validate([
            'audio' => ['required_without:text', 'nullable', 'file', 'max:10240'],
            'text' => ['required_without:audio', 'nullable', 'string', 'max:1000'],
            'language' => ['nullable', 'string', 'in:fr,en'],
        ]);

        return response()->json($this->voice->complete(
            $request->user(),
            $record,
            $request->file('audio'),
            $data['text'] ?? null,
            $data['language'] ?? null,
        ));
    }

    /** Vérifications de planning sans rien enregistrer. */
    public function preview(Request $request, int $voice): JsonResponse
    {
        $this->owned($request, $voice);

        return response()->json($this->tasks->preview($request->user(), $this->taskInput($request)));
    }

    /** Confirmation explicite : seule étape qui crée la tâche (ou la série). */
    public function confirm(Request $request, int $voice): JsonResponse
    {
        $record = $this->owned($request, $voice);
        $user = $request->user();
        $task = $this->taskInput($request);
        $finalText = $request->input('final_text', $record->final_text);
        $recurrence = $request->input('recurrence');

        if (is_array($recurrence) && ! empty($recurrence['frequency'])) {
            $result = $this->recurrences->createRule($user, $task, $recurrence, $record->id, $finalText);

            return response()->json([
                'rule_id' => $result['rule']->id,
                'first_task_id' => $result['first_task_id'],
                'created' => $result['created'],
                'skipped' => $result['skipped'],
            ], 201);
        }

        $created = $this->tasks->create(
            $user,
            array_merge($task, [
                'voice_transcription_id' => $record->id,
                'voice_final_text' => $finalText,
            ]),
            [
                'force' => $request->boolean('force'),
                'acknowledge_warnings' => $request->boolean('acknowledge_warnings'),
            ],
        );

        return response()->json(['task_id' => $created->id, 'status' => $created->status->value], 201);
    }

    /** Abandon : la transcription n'est pas supprimée, seulement marquée. */
    public function discard(Request $request, int $voice): JsonResponse
    {
        $record = $this->owned($request, $voice);

        if ($record->status !== VoiceStatus::Confirmed) {
            $record->update(['status' => VoiceStatus::Discarded]);
        }

        return response()->json(['ok' => true]);
    }

    private function taskInput(Request $request): array
    {
        return Arr::only((array) $request->input('task', []), self::TASK_FIELDS);
    }

    private function owned(Request $request, int $id): VoiceTranscription
    {
        $record = VoiceTranscription::where('user_id', $request->user()->id)->findOrFail($id);

        if ($record->status === VoiceStatus::Confirmed) {
            throw BusinessRuleException::make('already_confirmed', 'Cette dictée a déjà créé une tâche.', [], 409);
        }

        return $record;
    }
}