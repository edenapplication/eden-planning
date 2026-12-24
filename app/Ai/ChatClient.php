<?php

namespace App\Ai;

use App\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Appels de texte vers une IA. Bascule seule sur le fournisseur de secours en cas d'échec. */
class ChatClient
{
    /** Réponse JSON décodée (analyse des dictées, rédaction des rapports). */
    public function json(string $system, string $user, string $kind = 'llm', ?string $invalidMessage = null): array
    {
        $content = $this->run($kind, $system, $user, true, 0.0);
        $decoded = json_decode($this->stripFences($content), true);

        if (! is_array($decoded)) {
            throw BusinessRuleException::make(
                'extraction_invalid',
                $invalidMessage ?? 'La demande n\'a pas pu être comprise. Corrigez le texte ou utilisez le formulaire.',
                [],
                502,
            );
        }

        return $decoded;
    }

    /** Réponse en texte libre. */
    public function text(string $system, string $user, string $kind = 'report', float $temperature = 0.3): string
    {
        return trim($this->run($kind, $system, $user, false, $temperature));
    }

    private function run(string $kind, string $system, string $user, bool $json, float $temperature): string
    {
        $chain = AiConfig::chain($kind);

        if ($chain === []) {
            throw AiConfig::notConfigured();
        }

        $failure = null;

        foreach ($chain as $endpoint) {
            try {
                return $this->call($kind, $endpoint, $system, $user, $json, $temperature);
            } catch (AiCallFailed $e) {
                $failure = $e;
                Log::warning('Appel IA échoué : ' . $e->getMessage()); // jamais de contenu dicté
            }
        }

        throw $failure->toBusinessRule();
    }

    private function call(string $kind, AiEndpoint $endpoint, string $system, string $user, bool $json, float $temperature): string
    {
        $payload = [
            'model' => $endpoint->model,
            'temperature' => $temperature,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
        ];

        if ($json) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        // Modèles « gpt-oss » : on limite leur réflexion pour répondre vite et à moindre coût
        if (str_starts_with($endpoint->model, 'openai/gpt-oss')) {
            $payload['reasoning_effort'] = config("ai.{$kind}.reasoning_effort") ?: ($json ? 'low' : 'medium');
        }

        try {
            $response = Http::withToken($endpoint->apiKey)
                ->acceptJson()
                ->timeout((int) config("ai.{$kind}.timeout", 90))
                ->post($endpoint->baseUrl . '/chat/completions', $payload);
        } catch (Throwable) {
            throw new AiCallFailed($endpoint->provider, 0, 'connexion impossible');
        }

        if ($response->failed()) {
            throw new AiCallFailed($endpoint->provider, $response->status(), (string) $response->json('error.message', ''));
        }

        $content = $response->json('choices.0.message.content');

        if (! is_string($content) || trim($content) === '') {
            throw new AiCallFailed($endpoint->provider, 0, 'réponse vide');
        }

        return $content;
    }

    private function stripFences(string $content): string
    {
        return trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($content)));
    }
}