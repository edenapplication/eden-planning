<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class StatsExportService
{
    /** @return array<int, array{0: string, 1: callable}> */
    private function columns(): array
    {
        return [
            ['Tâches comptées', fn ($s) => $s['base']],
            ['Terminées', fn ($s) => $s['completed']],
            ['Taux de réalisation (%)', fn ($s) => $s['completion_rate']],
            ['Terminées dans les délais', fn ($s) => $s['on_time']],
            ['Respect des délais (%)', fn ($s) => $s['on_time_rate']],
            ['Respect de l\'échéance initiale (%)', fn ($s) => $s['on_time_original_rate']],
            ['En retard (ouvertes)', fn ($s) => $s['overdue_open']],
            ['Refusées', fn ($s) => $s['rejected']],
            ['Expirées', fn ($s) => $s['expired']],
            ['À venir (non échues)', fn ($s) => $s['upcoming']],
            ['Annulées (exclues)', fn ($s) => $s['cancelled']],
            ['Temps réel (h)', fn ($s) => round($s['actual_minutes'] / 60, 1)],
            ['Durée moyenne (min)', fn ($s) => $s['avg_minutes']],
            ['Temps estimé (h)', fn ($s) => round($s['estimated_minutes'] / 60, 1)],
            ['Évaluées', fn ($s) => $s['evaluated']],
            ['Non évaluées', fn ($s) => $s['not_evaluated']],
            ['Note moyenne (/5)', fn ($s) => $s['avg_rating']],
        ];
    }

    private function scopeText(array $stats): string
    {
        $f = $stats['filters'];

        return implode(' · ', array_filter([
            "{$f['users_count']} collaborateur(s)",
            $f['category'] ? "Catégorie : {$f['category']}" : 'Toutes les catégories',
            $f['exclude_personal'] ? 'Sans les tâches personnelles' : 'Avec les tâches personnelles',
        ]));
    }

    private function periodText(array $stats): string
    {
        return "du {$stats['period']['from_date']} au {$stats['period']['to_date']}";
    }

    // ---------------------------------------------------------------- Excel

    /** Écrit un fichier .xlsx temporaire et retourne son chemin. */
    public function xlsx(array $stats): string
    {
        $columns = $this->columns();
        $spreadsheet = new Spreadsheet();

        // Feuille 1 : synthèse
        $summary = $spreadsheet->getActiveSheet();
        $summary->setTitle('Synthèse');

        $rows = [
            ['Statistiques EDEN Planning'],
            ['Période', $this->periodText($stats)],
            ['Périmètre', $this->scopeText($stats)],
            ['Généré le', now()->setTimezone(config('app.display_timezone'))->format('d/m/Y H:i')],
            [],
            ['Indicateur', 'Valeur'],
        ];

        foreach ($columns as [$label, $get]) {
            $rows[] = [$label, $get($stats['totals'])];
        }

        $this->write($summary, $rows);
        $summary->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $summary->getStyle('A6:B6')->getFont()->setBold(true);
        $this->fit($summary, 2);

        // Feuille 2 : par collaborateur
        $this->table(
            $spreadsheet->createSheet(),
            'Par collaborateur',
            'Collaborateur',
            array_map(fn ($r) => [$r['user']['name'], $r['stats']], $stats['by_user']),
            $columns,
        );

        // Feuille 3 : par catégorie
        $this->table(
            $spreadsheet->createSheet(),
            'Par catégorie',
            'Catégorie',
            array_map(fn ($r) => [$r['name'], $r['stats']], $stats['by_category']),
            $columns,
        );

        $spreadsheet->setActiveSheetIndex(0);

        $path = tempnam(sys_get_temp_dir(), 'eden');
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    /** @param array<int, array{0: string, 1: array}> $items */
    private function table(Worksheet $sheet, string $title, string $firstHeader, array $items, array $columns): void
    {
        $sheet->setTitle($title);

        $rows = [array_merge([$firstHeader], array_map(fn ($c) => $c[0], $columns))];

        foreach ($items as [$name, $stats]) {
            $rows[] = array_merge([$name], array_map(fn ($c) => $c[1]($stats), $columns));
        }

        $this->write($sheet, $rows);

        $last = Coordinate::stringFromColumnIndex(count($columns) + 1);
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$last}1")->getAlignment()->setWrapText(true);
        $sheet->freezePane('B2');
        $this->fit($sheet, count($columns) + 1);
    }

    /**
     * Les textes sont écrits comme du texte (jamais comme formule) : un nom commençant par « = »
     * ne peut pas être interprété par Excel.
     *
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function write(Worksheet $sheet, array $rows): void
    {
        foreach (array_values($rows) as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                $cell = Coordinate::stringFromColumnIndex($c + 1) . ($r + 1);

                if (is_int($value) || is_float($value)) {
                    $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_NUMERIC);
                } else {
                    $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
                }
            }
        }
    }

    private function fit(Worksheet $sheet, int $columns): void
    {
        for ($i = 1; $i <= $columns; $i++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
    }

    // ---------------------------------------------------------------- PDF

    public function pdf(array $stats): string
    {
        $headers = ['Collaborateur', 'Tâches', 'Terminées', 'Réalisation', 'Délais', 'En retard', 'Refus./exp.', 'Temps réel', 'Note'];

        $row = fn (string $name, array $s) => [
            $name,
            $s['base'],
            $s['completed'],
            $this->pct($s['completion_rate']),
            $this->pct($s['on_time_rate']),
            $s['overdue_open'],
            $s['rejected'] + $s['expired'],
            number_format($s['actual_minutes'] / 60, 1, ',', ' ') . ' h',
            $s['avg_rating'] !== null ? number_format($s['avg_rating'], 1, ',', ' ') . '/5' : '—',
        ];

        $summary = array_map(fn ($c) => [$c[0], $this->value($c[1]($stats['totals']))], $this->columns());

        $html = view('exports.statistics', [
            'periodText' => $this->periodText($stats),
            'scopeText' => $this->scopeText($stats),
            'generated' => now()->setTimezone(config('app.display_timezone'))->format('d/m/Y H:i'),
            'summary' => $summary,
            'headers' => $headers,
            'userRows' => array_map(fn ($r) => $row($r['user']['name'], $r['stats']), $stats['by_user']),
            'categoryRows' => array_map(fn ($r) => $row($r['name'], $r['stats']), $stats['by_category']),
        ])->render();

        $dir = storage_path('app/dompdf');
        File::ensureDirectoryExists($dir);

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans'); // gère les accents
        $options->set('isRemoteEnabled', false);
        $options->set('tempDir', $dir);
        $options->set('fontCache', $dir);

        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();

        return $pdf->output();
    }

    private function pct(?float $v): string
    {
        return $v === null ? '—' : number_format($v, 1, ',', ' ') . ' %';
    }

    private function value(mixed $v): string
    {
        return match (true) {
            $v === null => '—',
            is_float($v) => number_format($v, 1, ',', ' '),
            default => (string) $v,
        };
    }
}