<?php

namespace App\Services;

use App\Enums\Appreciation;
use Carbon\CarbonImmutable;

/** Construit les tableaux d'un rapport à partir des données calculées (jamais par l'IA). */
class ReportTableBuilder
{
    /** @return array{columns: array<int, string>, rows: array<int, array<int, string>>, text_cols: int}|null */
    public function build(string $source, array $d): ?array
    {
        return match ($source) {
            'totals' => $this->totals($d),
            'by_user' => $this->byUser($d),
            'by_category' => $this->byCategory($d),
            'highlights' => $this->highlights($d),
            'delays' => $this->delays($d),
            'quality' => $this->quality($d),
            'upcoming' => $this->upcoming($d),
            default => null,
        };
    }

    private function totals(array $d): array
    {
        $c = $d['stats']['totals'];
        $p = $d['previous'];

        $items = [
            ['Tâches comptées', 'base', 'int'],
            ['Terminées', 'completed', 'int'],
            ['Taux de réalisation', 'completion_rate', 'pct'],
            ['Respect des délais', 'on_time_rate', 'pct'],
            ['En retard (non terminées)', 'overdue_open', 'int'],
            ['Refusées', 'rejected', 'int'],
            ['Expirées', 'expired', 'int'],
            ['Temps réel passé', 'actual_minutes', 'hours'],
            ['Note moyenne', 'avg_rating', 'rating'],
            ['Tâches non évaluées', 'not_evaluated', 'int'],
        ];

        $rows = array_map(function (array $item) use ($c, $p) {
            [$label, $key, $type] = $item;
            $cur = $c[$key] ?? null;
            $prev = $p[$key] ?? null;

            return [$label, $this->format($cur, $type), $this->format($prev, $type), $this->delta($cur, $prev, $type)];
        }, $items);

        return ['columns' => ['Indicateur', 'Période', 'Période précédente', 'Évolution'], 'rows' => $rows, 'text_cols' => 1];
    }

    private function byUser(array $d): ?array
    {
        $rows = array_map(fn (array $r) => [
            $r['user']['name'],
            $this->n($r['stats']['base']),
            $this->n($r['stats']['completed']),
            $this->pct($r['stats']['completion_rate']),
            $this->pct($r['stats']['on_time_rate']),
            $this->n($r['stats']['overdue_open']),
            $this->format($r['stats']['actual_minutes'], 'hours'),
            $this->format($r['stats']['avg_rating'], 'rating'),
        ], $d['stats']['by_user']);

        return $rows ? [
            'columns' => ['Collaborateur', 'Tâches', 'Terminées', 'Réalisation', 'Délais', 'En retard', 'Temps réel', 'Note'],
            'rows' => $rows,
            'text_cols' => 1,
        ] : null;
    }

    private function byCategory(array $d): ?array
    {
        $rows = array_map(fn (array $r) => [
            $r['name'],
            $this->n($r['stats']['base']),
            $this->n($r['stats']['completed']),
            $this->pct($r['stats']['completion_rate']),
            $this->pct($r['stats']['on_time_rate']),
            $this->format($r['stats']['actual_minutes'], 'hours'),
            $this->format($r['stats']['avg_rating'], 'rating'),
        ], $d['stats']['by_category']);

        return $rows ? [
            'columns' => ['Catégorie', 'Tâches', 'Terminées', 'Réalisation', 'Délais', 'Temps réel', 'Note'],
            'rows' => $rows,
            'text_cols' => 1,
        ] : null;
    }

    private function highlights(array $d): ?array
    {
        $rows = array_map(fn (array $t) => [
            $t['title'],
            $d['people'][$t['user_id']] ?? '—',
            $t['category'] ?? '—',
            $t['priority'],
            $t['on_time'] ? 'Dans les délais' : 'Hors délai',
        ], $d['highlights']);

        return $rows ? ['columns' => ['Tâche', 'Collaborateur', 'Catégorie', 'Priorité', 'Délai'], 'rows' => $rows, 'text_cols' => 5] : null;
    }

    private function delays(array $d): ?array
    {
        $rows = array_map(fn (array $t) => [
            $t['title'],
            $d['people'][$t['user_id']] ?? '—',
            $this->local($t['due_at'], 'd/m/Y'),
            $t['days_late'] === 0 ? 'moins d\'un jour' : $t['days_late'] . ' j',
        ], $d['delays']);

        return $rows ? ['columns' => ['Tâche', 'Collaborateur', 'Échéance', 'Retard'], 'rows' => $rows, 'text_cols' => 3] : null;
    }

    private function upcoming(array $d): ?array
    {
        $rows = array_map(fn (array $t) => [
            $t['title'],
            $d['people'][$t['user_id']] ?? '—',
            $this->local($t['due_at'], 'd/m/Y H:i'),
        ], $d['upcoming']);

        return $rows ? ['columns' => ['Tâche', 'Collaborateur', 'Échéance'], 'rows' => $rows, 'text_cols' => 3] : null;
    }

    private function quality(array $d): ?array
    {
        $t = $d['stats']['totals'];

        if ($t['evaluated'] === 0 && $t['not_evaluated'] === 0) {
            return null;
        }

        $rows = [];

        foreach (Appreciation::cases() as $case) {
            $count = $t['ratings'][$case->value] ?? 0;
            $rows[] = [$case->label(), $this->n($count), $t['evaluated'] > 0 ? $this->pct(100 * $count / $t['evaluated']) : '—'];
        }

        $rows[] = ['Non évaluées', $this->n($t['not_evaluated']), '—'];
        $rows[] = ['Note moyenne', $this->format($t['avg_rating'], 'rating'), '—'];

        return ['columns' => ['Appréciation', 'Nombre', 'Part'], 'rows' => $rows, 'text_cols' => 1];
    }

    // ---------------------------------------------------------------- Mise en forme

    private function n(mixed $v, int $decimals = 0): string
    {
        return $v === null ? '—' : number_format((float) $v, $decimals, ',', ' ');
    }

    private function pct(mixed $v): string
    {
        return $v === null ? '—' : $this->n($v, 1) . ' %';
    }

    private function format(mixed $v, string $type): string
    {
        return match ($type) {
            'pct' => $this->pct($v),
            'hours' => $v === null ? '—' : $this->n($v / 60, 1) . ' h',
            'rating' => $v === null ? '—' : $this->n($v, 1) . '/5',
            default => $this->n($v),
        };
    }

    private function delta(mixed $cur, mixed $prev, string $type): string
    {
        if ($cur === null || $prev === null) {
            return '—';
        }

        if ($type === 'hours') {
            $cur /= 60;
            $prev /= 60;
        }

        $diff = $cur - $prev;
        $decimals = in_array($type, ['pct', 'hours', 'rating'], true) ? 1 : 0;

        if (abs($diff) < ($decimals ? 0.05 : 0.5)) {
            return '=';
        }

        $unit = match ($type) {
            'pct' => ' pt',
            'hours' => ' h',
            default => '',
        };

        return ($diff > 0 ? '+' : '−') . $this->n(abs($diff), $decimals) . $unit;
    }

    private function local(string $iso, string $format): string
    {
        return CarbonImmutable::parse($iso)->setTimezone(config('app.display_timezone', 'Africa/Douala'))->format($format);
    }
}