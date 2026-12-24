<?php

namespace App\Voice;

use App\Ai\AiCallFailed;
use App\Ai\AiConfig;
use App\Ai\AiEndpoint;
use App\Contracts\SpeechToText;
use App\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class OpenAiCompatibleTranscriber implements SpeechToText
{
    public function transcribe(
        string $path,
        ?string $language = null,
        ?string $prompt = null,
        ?int $maxSeconds = null,
    ): TranscriptionResult {
        $chain = AiConfig::chain('stt');

        if ($chain === []) {
            throw AiConfig::notConfigured();
        }

        $failure = null;

        foreach ($chain as $endpoint) {
            try {
                return $this->call($endpoint, $path, $language, $prompt, $maxSeconds);
            } catch (AiCallFailed $e) {
                $failure = $e;
                Log::warning('Transcription échouée : ' . $e->getMessage());
            }
        }

        throw $failure->toBusinessRule();
    }

    private function call(AiEndpoint $endpoint, string $path, ?string $language, ?string $prompt, ?int $maxSeconds): TranscriptionResult
    {
        $fields = ['model' => $endpoint->model, 'temperature' => '0'];

        if ($language) {
            $fields['language'] = $language;
        }

        // Le « prompt » (noms de collaborateurs) aide les modèles de type Whisper
        if ($prompt && in_array($endpoint->provider, ['groq', 'openai'], true)) {
            $fields['prompt'] = $prompt;
        }

        // Permet de connaître la durée réelle de l'audio
        if ($endpoint->provider === 'groq') {
            $fields['response_format'] = 'verbose_json';
        }

        try {
            $response = Http::withToken($endpoint->apiKey)
                ->acceptJson()
                ->timeout((int) config('ai.stt.timeout', 60))
                ->attach('file', file_get_contents($path), basename($path))
                ->post($endpoint->baseUrl . '/audio/transcriptions', $fields);
        } catch (Throwable) {
            throw new AiCallFailed($endpoint->provider, 0, 'connexion impossible');
        }

        if ($response->failed()) {
            throw new AiCallFailed($endpoint->provider, $response->status(), (string) $response->json('error.message', ''));
        }

        $duration = (float) $response->json('duration', 0);

        if ($maxSeconds && $duration > $maxSeconds + 5) {
            throw BusinessRuleException::make('audio_too_long', 'Enregistrement trop long.');
        }

        return new TranscriptionResult(
            text: trim((string) $response->json('text', '')),
            language: $language, // le code demandé (fr, en), pas le nom renvoyé par le fournisseur
            duration: $duration,
        );
    }
}