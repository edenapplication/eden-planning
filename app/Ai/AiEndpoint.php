<?php

namespace App\Ai;

final class AiEndpoint
{
    public function __construct(
        public readonly string $provider,
        public readonly string $baseUrl,
        public readonly string $apiKey,
        public readonly string $model,
    ) {
    }
}