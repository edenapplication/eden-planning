<?php

namespace App\Contracts;

use App\Voice\TranscriptionResult;

interface SpeechToText
{
    public function transcribe(
        string $path,
        ?string $language = null,
        ?string $prompt = null,
        ?int $maxSeconds = null,
    ): TranscriptionResult;
}