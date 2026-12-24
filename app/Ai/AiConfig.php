<?php

namespace App\Ai;

use App\Exceptions\BusinessRuleException;

class AiConfig
{
    /**
     * Fournisseur principal puis, s'il est configuré, fournisseur de secours.
     * Un fournisseur sans clé API est ignoré.
     *
     * @param  string  $kind  stt, llm ou report
     * @return array<int, AiEndpoint>
     */
    public static function chain(string $kind): array
    {
        $cfg = config("ai.{$kind}", []);
        $chain = [];

        foreach ([
            [$cfg['provider'] ?? null, $cfg['model'] ?? null],
            [$cfg['fallback_provider'] ?? null, $cfg['fallback_model'] ?? null],
        ] as [$provider, $model]) {
            if (blank($provider) || blank($model)) {
                continue;
            }

            $settings = config("ai.providers.{$provider}");

            if (! is_array($settings) || blank($settings['key'] ?? null)) {
                continue;
            }

            $chain[] = new AiEndpoint($provider, rtrim($settings['base_url'], '/'), $settings['key'], $model);
        }

        return $chain;
    }

    public static function notConfigured(): BusinessRuleException
    {
        return BusinessRuleException::make(
            'ai_not_configured',
            'Le service d\'IA n\'est pas configuré (clé API manquante). Utilisez le formulaire.',
            [],
            503,
        );
    }
}