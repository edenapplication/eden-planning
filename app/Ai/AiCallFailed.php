<?php

namespace App\Ai;

use App\Exceptions\BusinessRuleException;
use RuntimeException;

/** Échec d'un appel à un fournisseur d'IA. Ne contient jamais le contenu envoyé. */
class AiCallFailed extends RuntimeException
{
    public function __construct(public readonly string $provider, public readonly int $status, string $detail = '')
    {
        parent::__construct("{$provider} : HTTP {$status} {$detail}");
    }

    public function toBusinessRule(): BusinessRuleException
    {
        return match (true) {
            $this->status === 429 => BusinessRuleException::make(
                'ai_rate_limited',
                'Le service d\'IA est momentanément saturé. Réessayez dans une minute ou utilisez le formulaire.',
                [],
                429,
            ),
            in_array($this->status, [401, 403], true) => BusinessRuleException::make(
                'ai_auth',
                'Le service d\'IA refuse la clé d\'accès : prévenez l\'administrateur.',
                [],
                503,
            ),
            default => BusinessRuleException::make(
                'ai_unavailable',
                'Le service d\'IA est indisponible. Utilisez le formulaire.',
                [],
                503,
            ),
        };
    }
}