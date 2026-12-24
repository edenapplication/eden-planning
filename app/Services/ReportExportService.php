<?php

namespace App\Services;

use App\Models\Report;
use App\Support\ReportFormatter;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;

class ReportExportService
{
    private function dates(Report $report): array
    {
        return [$report->period_from->format('d/m/Y'), $report->period_to->format('d/m/Y')];
    }

    private function generatedText(Report $report): string
    {
        $meta = $report->content['meta'] ?? [];
        $when = CarbonImmutable::parse($meta['generated_at'] ?? $report->created_at)
            ->setTimezone(config('app.display_timezone', 'Africa/Douala'))->format('d/m/Y H:i');

        return "Généré le {$when}" . (! empty($meta['generated_by']) ? " par {$meta['generated_by']}" : '');
    }

    private function scopeText(Report $report): string
    {
        $scope = $report->content['meta']['scope'] ?? [];

        return implode(' · ', array_filter([
            ($scope['users_count'] ?? 0) . ' collaborateur(s)',
            ! empty($scope['category']) ? 'Catégorie : ' . $scope['category'] : null,
            ! empty($scope['exclude_personal']) ? 'Sans les tâches personnelles' : null,
        ]));
    }

    // ---------------------------------------------------------------- PDF

    public function pdf(Report $report): string
    {
        [$from, $to] = $this->dates($report);

        $html = view('exports.report', [
            'report' => $report,
            'from' => $from,
            'to' => $to,
            'generated' => $this->generatedText($report),
            'scope' => $this->scopeText($report),
            'sections' => $report->content['sections'] ?? [],
        ])->render();

        $dir = storage_path('app/dompdf');
        File::ensureDirectoryExists($dir);

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('tempDir', $dir);
        $options->set('fontCache', $dir);

        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();

        return $pdf->output();
    }

    // ---------------------------------------------------------------- Word

    /** Écrit un fichier .docx temporaire et retourne son chemin. */
    public function docx(Report $report): string
    {
        Settings::setOutputEscapingEnabled(true); // « & » et « < » dans les textes ne cassent pas le document

        [$from, $to] = $this->dates($report);
        $muted = ['size' => 10, 'color' => '5D6F6E'];

        $word = new PhpWord();
        $word->setDefaultFontName('Calibri');
        $word->setDefaultFontSize(11);
        $word->getDocInfo()->setTitle($report->title)->setCreator('EDEN Planning');
        $word->addTitleStyle(1, ['bold' => true, 'size' => 20, 'color' => '0F766E'], ['spaceAfter' => 120]);
        $word->addTitleStyle(2, ['bold' => true, 'size' => 14, 'color' => '0F766E'], ['spaceBefore' => 280, 'spaceAfter' => 100]);

        $page = $word->addSection(['marginTop' => 1134, 'marginBottom' => 1134, 'marginLeft' => 1134, 'marginRight' => 1134]);
        $page->addFooter()->addPreserveText('Page {PAGE} sur {NUMPAGES}', ['size' => 9, 'color' => '5D6F6E'], ['alignment' => 'center']);

        $page->addTitle($report->title, 1);
        $page->addText("Période : du {$from} au {$to}", $muted);
        $page->addText('Périmètre : ' . $this->scopeText($report), $muted);
        $page->addText($this->generatedText($report), $muted);

        foreach ($report->content['sections'] ?? [] as $section) {
            $page->addTitle($section['title'], 2);

            if (! empty($section['table'])) {
                $this->addTable($page, $section['table']);
            }

            foreach (ReportFormatter::blocks($section['text'] ?? '') as $block) {
                if ($block['type'] === 'ul') {
                    foreach ($block['items'] as $item) {
                        $page->addListItem($item, 0);
                    }
                } else {
                    $page->addText($block['text'], null, ['spaceAfter' => 100]);
                }
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'rapport');
        IOFactory::createWriter($word, 'Word2007')->save($path);

        return $path;
    }

    private function addTable($page, array $table): void
    {
        $columns = count($table['columns']);
        $textCols = (int) ($table['text_cols'] ?? 1);
        $first = $columns > 4 ? 2600 : 3200;
        $rest = $columns > 1 ? intdiv(9400 - $first, $columns - 1) : 0;

        $t = $page->addTable(['borderSize' => 4, 'borderColor' => 'CFD8D7', 'cellMargin' => 50]);

        $t->addRow();

        foreach ($table['columns'] as $i => $label) {
            $t->addCell($i === 0 ? $first : $rest, ['bgColor' => 'E6F1F0'])
                ->addText($label, ['bold' => true, 'size' => 9], ['alignment' => $i < $textCols ? 'left' : 'right', 'spaceAfter' => 0]);
        }

        foreach ($table['rows'] as $row) {
            $t->addRow();

            foreach ($row as $i => $value) {
                $t->addCell($i === 0 ? $first : $rest)
                    ->addText((string) $value, ['size' => 9], ['alignment' => $i < $textCols ? 'left' : 'right', 'spaceAfter' => 0]);
            }
        }

        $page->addTextBreak(1);
    }
}