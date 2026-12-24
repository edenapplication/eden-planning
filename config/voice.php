<?php

return [
    // Utilisés pour le suivi d'usage (table ai_usage_logs)
    'stt' => [
        'provider' => env('AI_STT_PROVIDER', 'groq'),
    ],

    'llm' => [
        'provider' => env('AI_LLM_PROVIDER', 'groq'),
        'model' => env('AI_LLM_MODEL', 'openai/gpt-oss-120b'),
    ],

    'self_words' => ['moi', 'moi-meme', 'moi meme', 'je', 'me', 'myself', 'me'],
];