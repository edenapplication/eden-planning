<?php

return [
    // Tous ces services parlent le même protocole (compatible OpenAI) : seuls l'adresse, la clé et le modèle changent.
    'providers' => [
        'groq' => [
            'base_url' => 'https://api.groq.com/openai/v1',
            'key' => env('GROQ_API_KEY'),
        ],
        'mistral' => [
            'base_url' => 'https://api.mistral.ai/v1',
            'key' => env('MISTRAL_API_KEY'),
        ],
        'openai' => [
            'base_url' => 'https://api.openai.com/v1',
            'key' => env('OPENAI_API_KEY'),
        ],
    ],

    // Transcription de la voix
    'stt' => [
        'provider' => env('AI_STT_PROVIDER', 'groq'),
        'model' => env('AI_STT_MODEL', 'whisper-large-v3-turbo'),
        'fallback_provider' => env('AI_STT_FALLBACK_PROVIDER'),
        'fallback_model' => env('AI_STT_FALLBACK_MODEL'),
        'timeout' => 60,
    ],

    // Compréhension de la dictée (extraction des champs de la tâche)
    'llm' => [
        'provider' => env('AI_LLM_PROVIDER', 'groq'),
        'model' => env('AI_LLM_MODEL', 'openai/gpt-oss-120b'),
        'fallback_provider' => env('AI_LLM_FALLBACK_PROVIDER'),
        'fallback_model' => env('AI_LLM_FALLBACK_MODEL'),
        'reasoning_effort' => env('AI_LLM_REASONING', 'low'),
        'timeout' => 90,
    ],

    // Rédaction des rapports : par défaut le même modèle, réglable à part
    'report' => [
        'provider' => env('AI_REPORT_PROVIDER', env('AI_LLM_PROVIDER', 'groq')),
        'model' => env('AI_REPORT_MODEL', env('AI_LLM_MODEL', 'openai/gpt-oss-120b')),
        'fallback_provider' => env('AI_REPORT_FALLBACK_PROVIDER', env('AI_LLM_FALLBACK_PROVIDER')),
        'fallback_model' => env('AI_REPORT_FALLBACK_MODEL', env('AI_LLM_FALLBACK_MODEL')),
        'reasoning_effort' => env('AI_REPORT_REASONING', 'low'),
        'timeout' => 120,
    ],
];