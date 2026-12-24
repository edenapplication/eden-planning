<?php

namespace App\Voice;

use App\Ai\ChatClient;
use App\Contracts\TaskExtractor;

class OpenAiCompatibleTaskExtractor implements TaskExtractor
{
    public function __construct(private ChatClient $chat)
    {
    }

    public function extract(string $text, array $context): array
    {
        return $this->chat->json(TaskExtractionPrompt::system($context), $text, 'llm');
    }
}