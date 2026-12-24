<?php

namespace App\Contracts;

interface TaskExtractor
{
    /**
     * Retourne les champs bruts extraits du texte dicté (voir le schéma dans OllamaTaskExtractor).
     *
     * @param  array{now: \Carbon\CarbonInterface, categories: array<int, string>}  $context
     */
    public function extract(string $text, array $context): array;
}