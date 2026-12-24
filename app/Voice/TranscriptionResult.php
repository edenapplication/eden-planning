<?php

namespace App\Voice;

final class TranscriptionResult
{
    public function __construct(
        public readonly string $text,
        public readonly ?string $language,
        public readonly float $duration,
    ) {
    }
}