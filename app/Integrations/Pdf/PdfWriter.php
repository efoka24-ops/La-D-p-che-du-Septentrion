<?php

declare(strict_types=1);

namespace App\Integrations\Pdf;

/**
 * Petit générateur PDF texte (A4, polices de base Helvetica et Times, codage Windows-1252), sans dépendance :
 * l'édition du jour n'a besoin que de titres, de paragraphes et de filets. Mémoire faible (128 Mo chez Camoo)
 * et nombre de pages plafonné : au-delà, le texte est coupé et la dernière page le signale.
 */
final class PdfWriter
{
    private const WIDTH = 595.28;
    private const HEIGHT = 841.89;
    private const MARGIN = 50.0;
    private const FONTS = ['regular' => ['F1', 'Helvetica'], 'bold' => ['F2', 'Helvetica-Bold'], 'title' => ['F3', 'Times-Bold'], 'italic' => ['F4', 'Helvetica-Oblique']];

    /** Largeurs Helvetica (millièmes de corps) ; les lettres accentuées prennent la largeur de leur lettre de base. */
    private const WIDTHS = [
        ' ' => 278, '!' => 278, '"' => 355, "'" => 191, '(' => 333, ')' => 333, ',' => 278, '-' => 333, '.' => 278, '/' => 278,
        ':' => 278, ';' => 278, '?' => 556, '%' => 889, '&' => 667, '«' => 556, '»' => 556, '’' => 222, '–' => 556, '—' => 1000,
        'A' => 667, 'B' => 667, 'C' => 722, 'D' => 722, 'E' => 667, 'F' => 611, 'G' => 778, 'H' => 722, 'I' => 278, 'J' => 500, 'K' => 667, 'L' => 556, 'M' => 833,
        'N' => 722, 'O' => 778, 'P' => 667, 'Q' => 778, 'R' => 722, 'S' => 667, 'T' => 611, 'U' => 722, 'V' => 667, 'W' => 944, 'X' => 667, 'Y' => 667, 'Z' => 611,
        'a' => 556, 'b' => 556, 'c' => 500, 'd' => 556, 'e' => 556, 'f' => 278, 'g' => 556, 'h' => 556, 'i' => 222, 'j' => 222, 'k' => 500, 'l' => 222, 'm' => 833,
        'n' => 556, 'o' => 556, 'p' => 556, 'q' => 556, 'r' => 333, 's' => 500, 't' => 278, 'u' => 556, 'v' => 500, 'w' => 722, 'x' => 500, 'y' => 500, 'z' => 500,
    ];

    /** @var list<string> flux de chaque page */
    private array $pages = [];
    private float $y = 0.0;
    private bool $truncated = false;

    public function __construct(private int $maxPages = 40, private bool $compress = true, private string $footer = '')
    {
    }

    public function addPage(): bool
    {
        if (count($this->pages) >= $this->maxPages) {
            $this->truncated = true;

            return false;
        }
        $this->pages[] = '';
        $this->y = self::HEIGHT - self::MARGIN;

        return true;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    public function truncated(): bool
    {
        return $this->truncated;
    }

    /** Place restante sur la page, en points. */
    public function remaining(): float
    {
        return $this->y - self::MARGIN - 20;
    }

    public function text(string $text, float $size = 10.5, string $font = 'regular', float $leading = 1.4, float $after = 6.0): void
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '' || $this->truncated) {
            return;
        }
        foreach ($this->wrap($text, $size, $font) as $line) {
            if ($this->pages === [] || $this->y - $size * $leading < self::MARGIN + 20) {
                if (!$this->addPage()) {
                    return;
                }
            }
            $this->y -= $size * $leading;
            $this->pages[count($this->pages) - 1] .= sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", self::FONTS[$font][0], $size, self::MARGIN, $this->y, self::escape($line));
        }
        $this->y -= $after;
    }

    public function rule(float $after = 10.0): void
    {
        if ($this->pages === [] || $this->truncated) {
            return;
        }
        $this->y -= 4;
        $this->pages[count($this->pages) - 1] .= sprintf("0.6 w %.2F %.2F m %.2F %.2F l S\n", self::MARGIN, $this->y, self::WIDTH - self::MARGIN, $this->y);
        $this->y -= $after;
    }

    public function output(): string
    {
        $objects = [];
        $fontIds = [];
        // 1 : catalogue, 2 : arbre des pages, puis polices, puis pages et leurs flux
        $next = 3;
        foreach (self::FONTS as [$name, $base]) {
            $fontIds[$name] = $next;
            $objects[$next++] = "<< /Type /Font /Subtype /Type1 /BaseFont /$base /Encoding /WinAnsiEncoding >>";
        }
        $fontRes = implode(' ', array_map(fn ($n, $id) => "/$n $id 0 R", array_keys($fontIds), $fontIds));
        $kids = [];
        $total = count($this->pages);
        foreach ($this->pages as $i => $content) {
            if ($this->footer !== '') {
                $label = $this->footer . '  -  ' . ($i + 1) . ' / ' . $total;
                $content .= sprintf("BT /F1 8.0 Tf %.2F %.2F Td (%s) Tj ET\n", self::MARGIN, 28.0, self::escape($label));
            }
            $stream = $this->compress && function_exists('gzcompress') ? (string) gzcompress($content, 6) : $content;
            $filter = $stream !== $content ? ' /Filter /FlateDecode' : '';
            $streamId = $next++;
            $objects[$streamId] = "<< /Length " . strlen($stream) . "$filter >>\nstream\n$stream\nendstream";
            $pageId = $next++;
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << %s >> >> /Contents %d 0 R >>', self::WIDTH, self::HEIGHT, $fontRes, $streamId);
            $kids[] = "$pageId 0 R";
        }
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    /** @return list<string> */
    private function wrap(string $text, float $size, string $font): array
    {
        $max = self::WIDTH - 2 * self::MARGIN;
        $lines = [];
        $line = '';
        foreach (explode(' ', $text) as $word) {
            $candidate = $line === '' ? $word : "$line $word";
            if ($line !== '' && $this->width($candidate, $size, $font) > $max) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $candidate;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    private function width(string $text, float $size, string $font): float
    {
        $units = 0;
        foreach (mb_str_split($text) as $char) {
            $base = self::WIDTHS[$char] ?? self::WIDTHS[self::baseLetter($char)] ?? 556;
            $units += $base;
        }
        $factor = match ($font) {
            'bold' => 1.08,
            'title' => 1.02,
            default => 1.0,
        };

        return $units * $size / 1000 * $factor * 1.03; // petite marge de sécurité
    }

    private static function baseLetter(string $char): string
    {
        $plain = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $char);

        return $plain === false || $plain === '' ? $char : $plain[0];
    }

    private static function escape(string $text): string
    {
        $encoded = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');

        return strtr($encoded, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }
}
