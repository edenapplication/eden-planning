<?php

namespace App\Console\Commands;

use App\Ai\AiConfig;
use App\Ai\ChatClient;
use App\Contracts\SpeechToText;
use App\Contracts\TaskExtractor;
use App\Exceptions\BusinessRuleException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class AiTest extends Command
{
    protected $signature = 'ai:test
        {audio? : Fichier audio à transcrire (m4a, mp3, wav, webm...)}
        {--stt-provider= : Essayer un autre fournisseur de transcription}
        {--stt-model= : Modèle de transcription}
        {--llm-provider= : Essayer un autre fournisseur d\'analyse}
        {--llm-model= : Modèle d\'analyse}';

    protected $description = 'Vérifie les clés API et mesure la vitesse de la transcription et de l\'analyse.';

    public function handle(ChatClient $chat, SpeechToText $stt, TaskExtractor $extractor): int
    {
        // Les options remplacent temporairement la configuration, sans secours, pour comparer proprement
        foreach (['stt', 'llm'] as $kind) {
            if ($this->option("{$kind}-provider")) {
                config(["ai.{$kind}.provider" => $this->option("{$kind}-provider")]);
                config(["ai.{$kind}.model" => $this->option("{$kind}-model") ?: config("ai.{$kind}.model")]);
                config(["ai.{$kind}.fallback_provider" => null]);
            }
        }

        foreach (['stt' => 'Transcription', 'llm' => 'Analyse'] as $kind => $label) {
            $chain = AiConfig::chain($kind);

            $this->line($label . ' : ' . ($chain
                ? implode(' puis ', array_map(fn ($e) => "{$e->provider} / {$e->model}", $chain))
                : 'AUCUNE CLÉ CONFIGURÉE'));
        }

        try {
            $start = microtime(true);
            $answer = $chat->json('Réponds uniquement par un objet JSON {"ok": true}.', 'Test de connexion.', 'llm');
            $this->info(sprintf('Analyse : OK en %.1f s (%s)', microtime(true) - $start, json_encode($answer)));
        } catch (BusinessRuleException $e) {
            $this->error("Analyse : ÉCHEC — {$e->getMessage()}");

            return self::FAILURE;
        }

        $path = $this->argument('audio');

        if (! $path) {
            $this->line('Ajoutez le chemin d\'un fichier audio pour tester aussi la transcription.');

            return self::SUCCESS;
        }

        if (! is_file($path)) {
            $this->error("Fichier introuvable : {$path}");

            return self::FAILURE;
        }

        try {
            $start = microtime(true);
            $result = $stt->transcribe($path, 'fr');
            $this->info(sprintf('Transcription : OK en %.1f s (audio : %.0f s)', microtime(true) - $start, $result->duration));
            $this->line('Texte : ' . $result->text);

            $start = microtime(true);
            $raw = $extractor->extract($result->text, [
                'now' => CarbonImmutable::now(config('app.display_timezone')),
                'categories' => [],
            ]);
            $this->info(sprintf('Extraction des champs : OK en %.1f s', microtime(true) - $start));
            $this->line(json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (BusinessRuleException $e) {
            $this->error("ÉCHEC — {$e->getMessage()}");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}