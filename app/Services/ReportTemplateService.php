<?php

namespace App\Services;

use App\Models\ReportTemplate;

class ReportTemplateService
{
    public const MODES = ['data', 'ai', 'both', 'manual'];

    public const SOURCES = ['overview', 'totals', 'by_user', 'by_category', 'highlights', 'delays', 'quality', 'upcoming', 'none'];

    /** Crée le modèle par défaut s'il n'existe aucun modèle. */
    public function ensureDefault(): void
    {
        if (ReportTemplate::query()->exists()) {
            return;
        }

        ReportTemplate::create([
            'name' => 'Rapport d\'activité standard',
            'description' => 'Résumé, chiffres clés, activité par collaborateur et par catégorie, faits marquants, retards, évaluations, perspectives et recommandations.',
            'sections' => self::defaultSections(),
            'is_default' => true,
        ]);
    }

    public function resolve(?int $id): ReportTemplate
    {
        $this->ensureDefault();

        return ($id ? ReportTemplate::find($id) : null)
            ?? ReportTemplate::where('is_default', true)->first()
            ?? ReportTemplate::orderBy('id')->firstOrFail();
    }

    /**
     * Sections valides et activées, nettoyées.
     *
     * @return array<int, array{key: string, title: string, source: string, mode: string, instruction: string}>
     */
    public function sectionsOf(ReportTemplate $template): array
    {
        $seen = [];
        $out = [];

        foreach ((array) $template->sections as $s) {
            $key = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($s['key'] ?? '')));

            if ($key === '' || isset($seen[$key]) || ($s['enabled'] ?? true) === false) {
                continue;
            }

            $seen[$key] = true;

            $out[] = [
                'key' => $key,
                'title' => mb_substr(trim((string) ($s['title'] ?? $key)), 0, 150),
                'source' => in_array($s['source'] ?? null, self::SOURCES, true) ? $s['source'] : 'none',
                'mode' => in_array($s['mode'] ?? null, self::MODES, true) ? $s['mode'] : 'ai',
                'instruction' => mb_substr(trim((string) ($s['instruction'] ?? '')), 0, 1000),
            ];
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public static function defaultSections(): array
    {
        return [
            ['key' => 'summary', 'title' => 'Résumé', 'source' => 'overview', 'mode' => 'ai', 'enabled' => true,
                'instruction' => 'Rédige un résumé de 5 à 7 lignes pour la direction : niveau d\'activité, taux de réalisation et respect des délais, évolution par rapport à la période précédente, principal point d\'attention.'],
            ['key' => 'kpi', 'title' => 'Chiffres clés', 'source' => 'totals', 'mode' => 'data', 'enabled' => true, 'instruction' => ''],
            ['key' => 'people', 'title' => 'Activité par collaborateur', 'source' => 'by_user', 'mode' => 'both', 'enabled' => true,
                'instruction' => 'Commente en 4 à 6 lignes la répartition du travail et les écarts notables entre collaborateurs. Reste factuel, sans classement ni jugement sur les personnes.'],
            ['key' => 'categories', 'title' => 'Activité par catégorie', 'source' => 'by_category', 'mode' => 'both', 'enabled' => true,
                'instruction' => 'Commente en 3 à 5 lignes les catégories qui concentrent le plus d\'activité et celles où les délais ou la réalisation sont plus faibles.'],
            ['key' => 'highlights', 'title' => 'Faits marquants', 'source' => 'highlights', 'mode' => 'both', 'enabled' => true,
                'instruction' => 'Présente 4 à 8 réalisations marquantes sous forme de liste à puces, à partir des tâches fournies (priorité la plus haute en premier).'],
            ['key' => 'delays', 'title' => 'Retards et difficultés', 'source' => 'delays', 'mode' => 'both', 'enabled' => true,
                'instruction' => 'Analyse en 4 à 6 lignes les retards, refus et expirations. Cite les tâches en retard fournies et leur ancienneté. Les causes possibles sont des hypothèses, pas des certitudes.'],
            ['key' => 'quality', 'title' => 'Évaluations et qualité', 'source' => 'quality', 'mode' => 'both', 'enabled' => true,
                'instruction' => 'Commente en 3 à 5 lignes les évaluations : note moyenne, répartition, tâches non évaluées. Ne détaille aucune évaluation individuelle.'],
            ['key' => 'upcoming', 'title' => 'Perspectives', 'source' => 'upcoming', 'mode' => 'both', 'enabled' => true,
                'instruction' => 'Présente les échéances des 14 prochains jours en 3 à 6 lignes et signale les risques de surcharge.'],
            ['key' => 'recommendations', 'title' => 'Recommandations', 'source' => 'overview', 'mode' => 'ai', 'enabled' => true,
                'instruction' => 'Propose 3 à 5 recommandations concrètes et priorisées, sous forme de liste à puces, déduites uniquement des données.'],
        ];
    }
}