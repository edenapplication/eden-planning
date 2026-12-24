<?php

namespace App\Support;

/** Découpe un texte de rapport en paragraphes et listes à puces (lignes commençant par « - »). */
final class ReportFormatter
{
    /** @return array<int, array{type: string, text?: string, items?: array<int, string>}> */
    public static function blocks(?string $text): array
    {
        $blocks = [];
        $paragraph = [];
        $list = [];

        $flushParagraph = function () use (&$blocks, &$paragraph) {
            if ($paragraph) {
                $blocks[] = ['type' => 'p', 'text' => implode(' ', $paragraph)];
                $paragraph = [];
            }
        };

        $flushList = function () use (&$blocks, &$list) {
            if ($list) {
                $blocks[] = ['type' => 'ul', 'items' => $list];
                $list = [];
            }
        };

        foreach (preg_split('/\R/u', (string) $text) as $line) {
            $line = trim($line);

            if ($line === '') {
                $flushParagraph();
                $flushList();

                continue;
            }

            if (preg_match('/^[-•*]\s+(.+)$/u', $line, $m)) {
                $flushParagraph();
                $list[] = $m[1];

                continue;
            }

            $flushList();
            $paragraph[] = $line;
        }

        $flushParagraph();
        $flushList();

        return $blocks;
    }
}