<?php
declare(strict_types=1);

namespace App\Domain\Business;

/**
 * A minimal PDF 1.4 writer.
 *
 * Shared hosting has no Composer, so FPDF, TCPDF, mPDF and Dompdf are all
 * unavailable. This class writes the file format directly: a catalog, a page
 * tree, one content stream per page and a cross-reference table.
 *
 * Only the standard Helvetica faces are used, so nothing has to be embedded
 * and the output stays small. The consequence is that text is WinAnsi
 * encoded: a character outside that set is transliterated, and a character
 * that cannot be transliterated becomes a question mark. The help centre
 * says so rather than hiding it.
 *
 * Coordinates are millimetres measured from the TOP left of the page, which
 * is how a layout is normally written down. The PDF origin is the bottom
 * left, so every coordinate is flipped on the way out.
 */
final class PdfWriter
{
    /** Widths of the printable characters of Helvetica, in 1/1000 em. */
    private const WIDTHS = [
        ' ' => 278, '!' => 278, '"' => 355, '#' => 556, '$' => 556, '%' => 889, '&' => 667, '\'' => 191,
        '(' => 333, ')' => 333, '*' => 389, '+' => 584, ',' => 278, '-' => 333, '.' => 278, '/' => 278,
        '0' => 556, '1' => 556, '2' => 556, '3' => 556, '4' => 556, '5' => 556, '6' => 556, '7' => 556,
        '8' => 556, '9' => 556, ':' => 278, ';' => 278, '<' => 584, '=' => 584, '>' => 584, '?' => 556,
        '@' => 1015, 'A' => 667, 'B' => 667, 'C' => 722, 'D' => 722, 'E' => 667, 'F' => 611, 'G' => 778,
        'H' => 722, 'I' => 278, 'J' => 500, 'K' => 667, 'L' => 556, 'M' => 833, 'N' => 722, 'O' => 778,
        'P' => 667, 'Q' => 778, 'R' => 722, 'S' => 667, 'T' => 611, 'U' => 722, 'V' => 667, 'W' => 944,
        'X' => 667, 'Y' => 667, 'Z' => 611, '[' => 278, '\\' => 278, ']' => 278, '^' => 469, '_' => 556,
        '`' => 333, 'a' => 556, 'b' => 556, 'c' => 500, 'd' => 556, 'e' => 556, 'f' => 278, 'g' => 556,
        'h' => 556, 'i' => 222, 'j' => 222, 'k' => 500, 'l' => 222, 'm' => 833, 'n' => 556, 'o' => 556,
        'p' => 556, 'q' => 556, 'r' => 333, 's' => 500, 't' => 278, 'u' => 556, 'v' => 500, 'w' => 722,
        'x' => 500, 'y' => 500, 'z' => 500, '{' => 334, '|' => 260, '}' => 334, '~' => 584,
    ];

    /** The same table for Helvetica-Bold, which is a little wider. */
    private const WIDTHS_BOLD = [
        ' ' => 278, '!' => 333, '"' => 474, '#' => 556, '$' => 556, '%' => 889, '&' => 722, '\'' => 238,
        '(' => 333, ')' => 333, '*' => 389, '+' => 584, ',' => 278, '-' => 333, '.' => 278, '/' => 278,
        '0' => 556, '1' => 556, '2' => 556, '3' => 556, '4' => 556, '5' => 556, '6' => 556, '7' => 556,
        '8' => 556, '9' => 556, ':' => 333, ';' => 333, '<' => 584, '=' => 584, '>' => 584, '?' => 611,
        '@' => 975, 'A' => 722, 'B' => 722, 'C' => 722, 'D' => 722, 'E' => 667, 'F' => 611, 'G' => 778,
        'H' => 722, 'I' => 278, 'J' => 556, 'K' => 722, 'L' => 611, 'M' => 833, 'N' => 722, 'O' => 778,
        'P' => 667, 'Q' => 778, 'R' => 722, 'S' => 667, 'T' => 611, 'U' => 722, 'V' => 667, 'W' => 944,
        'X' => 667, 'Y' => 667, 'Z' => 611, '[' => 333, '\\' => 278, ']' => 333, '^' => 584, '_' => 556,
        '`' => 333, 'a' => 556, 'b' => 611, 'c' => 556, 'd' => 611, 'e' => 556, 'f' => 333, 'g' => 611,
        'h' => 611, 'i' => 278, 'j' => 278, 'k' => 556, 'l' => 278, 'm' => 889, 'n' => 611, 'o' => 611,
        'p' => 611, 'q' => 611, 'r' => 389, 's' => 556, 't' => 333, 'u' => 611, 'v' => 556, 'w' => 778,
        'x' => 556, 'y' => 556, 'z' => 500, '{' => 389, '|' => 280, '}' => 389, '~' => 584,
    ];

    private string $title;
    private string $author;
    private float $pageWidth;
    private float $pageHeight;

    /** @var array<int,array<int,string>> the content operators of each page */
    private array $pages = [];

    public function __construct(string $title = 'Document', string $author = 'JiSo', string $pageSize = 'A4')
    {
        $this->title = $title;
        $this->author = $author;

        [$this->pageWidth, $this->pageHeight] = match (strtoupper($pageSize)) {
            'A5'    => [148.0, 210.0],
            'LETTER' => [215.9, 279.4],
            default => [210.0, 297.0],
        };
    }

    /** Millimetres to PDF points. */
    public static function mm(float $value): float
    {
        return $value * 72.0 / 25.4;
    }

    /** The width of the page in millimetres. */
    public function pageWidth(): float
    {
        return $this->pageWidth;
    }

    /** The height of the page in millimetres. */
    public function pageHeight(): float
    {
        return $this->pageHeight;
    }

    /** Start a new page. */
    public function addPage(): void
    {
        $this->pages[] = [];
    }

    /**
     * Draw a line of text. The baseline sits at $y millimetres from the top.
     */
    public function text(string $value, float $x, float $y, float $size = 10.0, bool $bold = false): void
    {
        $this->ensurePage();
        $encoded = $this->encode($value);
        $this->push(sprintf(
            "BT\n/F%d %s Tf\n1 0 0 1 %s %s Tm\n(%s) Tj\nET",
            $bold ? 2 : 1,
            $this->number($size),
            $this->number(self::mm($x)),
            $this->number(self::mm($this->pageHeight - $y)),
            $encoded
        ));
    }

    /**
     * Draw a line of text that wraps at $maxWidth millimetres.
     *
     * @return float the y coordinate of the line below the last one drawn
     */
    public function textWrapped(
        string $value,
        float $x,
        float $y,
        float $size,
        float $maxWidth,
        ?bool $bold = null,
        float $leading = 0.0
    ): float {
        $bold = $bold ?? false;
        $leading = $leading > 0 ? $leading : $size * 0.45;
        $lines = $this->wrap($value, $size, $maxWidth, $bold);
        foreach ($lines as $index => $line) {
            $this->text($line, $x, $y + ($index * $leading), $size, $bold);
        }
        return $y + (count($lines) * $leading);
    }

    /** Draw a straight line. */
    public function rule(float $x1, float $y1, float $x2, float $y2, float $width = 0.2): void
    {
        $this->ensurePage();
        $this->push(sprintf(
            "%s w\n%s %s m\n%s %s l\nS",
            $this->number(self::mm($width)),
            $this->number(self::mm($x1)),
            $this->number(self::mm($this->pageHeight - $y1)),
            $this->number(self::mm($x2)),
            $this->number(self::mm($this->pageHeight - $y2))
        ));
    }

    /** Fill a rectangle. The colour is given as 0..1 components. */
    public function rect(float $x, float $y, float $width, float $height, array $rgb = [0.9, 0.9, 0.9]): void
    {
        $r = (float) ($rgb[0] ?? 0);
        $g = (float) ($rgb[1] ?? 0);
        $b = (float) ($rgb[2] ?? 0);

        $this->ensurePage();
        $this->push(sprintf(
            "%s %s %s rg\n%s %s %s %s re\nf",
            $this->number($r),
            $this->number($g),
            $this->number($b),
            $this->number(self::mm($x)),
            $this->number(self::mm($this->pageHeight - $y - $height)),
            $this->number(self::mm($width)),
            $this->number(self::mm($height))
        ));
    }

    /**
     * The width of a string in millimetres at the given size.
     */
    public function widthOf(string $value, float $size, bool $bold = false): float
    {
        $table = $bold ? self::WIDTHS_BOLD : self::WIDTHS;
        $total = 0;
        foreach (str_split($this->toWinAnsi($value)) as $char) {
            $total += $table[$char] ?? 556;
        }
        return ($total / 1000.0) * $size;
    }

    /**
     * Split a string into lines that fit into $maxWidth millimetres.
     *
     * @return array<int,string>
     */
    public function wrap(string $value, float $size, float $maxWidth, bool $bold = false): array
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        if ($value === '') {
            return [''];
        }

        $lines = [];
        $current = '';
        foreach (explode(' ', $value) as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($this->widthOf($candidate, $size, $bold) <= $maxWidth) {
                $current = $candidate;
                continue;
            }
            if ($current !== '') {
                $lines[] = $current;
            }
            // A single word that is too long is broken by character.
            while ($this->widthOf($word, $size, $bold) > $maxWidth && strlen($word) > 1) {
                $cut = strlen($word);
                while ($cut > 1 && $this->widthOf(substr($word, 0, $cut), $size, $bold) > $maxWidth) {
                    $cut--;
                }
                $lines[] = substr($word, 0, $cut);
                $word = substr($word, $cut);
            }
            $current = $word;
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        return $lines;
    }

    /**
     * Build the PDF file.
     */
    public function output(): string
    {
        if ($this->pages === []) {
            $this->addPage();
        }

        $objects = [];
        $pageCount = count($this->pages);

        // 1: catalog, 2: pages, 3: font F1, 4: font F2,
        // then two objects per page (page + content stream).
        $firstPageObject = 5;
        $kids = [];
        for ($i = 0; $i < $pageCount; $i++) {
            $kids[] = ($firstPageObject + ($i * 2)) . ' 0 R';
        }

        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objects[2] = sprintf("<< /Type /Pages /Count %d /Kids [%s] >>", $pageCount, implode(' ', $kids));
        $objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";

        foreach ($this->pages as $index => $page) {
            $pageObject = $firstPageObject + ($index * 2);
            $contentObject = $pageObject + 1;
            $stream = implode("\n", $page);

            $objects[$pageObject] = sprintf(
                "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>",
                $this->number(self::mm($this->pageWidth)),
                $this->number(self::mm($this->pageHeight)),
                $contentObject
            );
            $objects[$contentObject] = sprintf(
                "<< /Length %d >>\nstream\n%s\nendstream",
                strlen($stream),
                $stream
            );
        }

        $maxObject = max(array_keys($objects));
        $infoNumber = $maxObject + 1;
        $info = sprintf(
            "<< /Title (%s) /Author (%s) /Producer (JiSo) /CreationDate (D:%s) >>",
            $this->encode($this->title),
            $this->encode($this->author),
            gmdate('YmdHis')
        );

        $pdf = "%PDF-1.4\n";
        // A binary comment tells a reader that the file holds binary data.
        $pdf .= "%\xE2\xE3\xCF\xD3\n";

        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= sprintf("%d 0 obj\n%s\nendobj\n", $number, $body);
        }
        $offsets[$infoNumber] = strlen($pdf);
        $pdf .= sprintf("%d 0 obj\n%s\nendobj\n", $infoNumber, $info);

        $xrefOffset = strlen($pdf);
        $pdf .= sprintf("xref\n0 %d\n", $infoNumber + 1);
        $pdf .= "0000000000 65535 f \n";
        for ($number = 1; $number <= $infoNumber; $number++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$number] ?? 0);
        }
        $pdf .= sprintf(
            "trailer\n<< /Size %d /Root 1 0 R /Info %d 0 R >>\nstartxref\n%d\n%%%%EOF\n",
            $infoNumber + 1,
            $infoNumber,
            $xrefOffset
        );

        return $pdf;
    }

    /** Make sure there is a page to draw on. */
    private function ensurePage(): void
    {
        if ($this->pages === []) {
            $this->addPage();
        }
    }

    /** Append an operator to the current page. */
    private function push(string $operator): void
    {
        $this->ensurePage();
        $index = count($this->pages) - 1;
        $this->pages[$index][] = $operator;
    }

    /**
     * Convert a UTF-8 string into the WinAnsi bytes the font can show.
     *
     * A character that cannot be transliterated becomes a question mark.
     */
    private function toWinAnsi(string $value): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $value);
        if ($converted === false) {
            $converted = preg_replace('/[^\x20-\x7E]/', '?', $value) ?? '';
        }
        return preg_replace('/[^\x20-\x7E]/', '?', $converted) ?? $converted;
    }

    /**
     * Convert a UTF-8 string into bytes that are safe inside a PDF string
     * literal.
     */
    private function encode(string $value): string
    {
        return str_replace(
            ['\\', '(', ')', "\r", "\n"],
            ['\\\\', '\\(', '\\)', ' ', ' '],
            $this->toWinAnsi($value)
        );
    }

    /** Format a number for the content stream. */
    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.') ?: '0';
    }
}
