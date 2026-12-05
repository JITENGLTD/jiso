<?php
declare(strict_types=1);

namespace App\Domain\Business;

use App\Core\Settings;

/**
 * Lays out an invoice, a receipt or a quote as a PDF.
 *
 * The document is rebuilt every time it is asked for, so a change to a line
 * item always produces a fresh document. The stored record stays the single
 * source of truth.
 *
 * The fields on the page are the ones a Nigerian business needs for the
 * document to work as a VAT invoice: the supplier's name and address, the
 * supplier's tax id and registration number, the buyer's name and address,
 * the document number, the date of supply, the gross amount and the tax
 * charged with its rate, shown apart from the net.
 */
final class DocumentPdf
{
    /** The setting that says how many minor units make one currency unit. */
    public const SETTING_SUBUNITS = 'business.currency_subunits';

    /** The right margin of the page in millimetres. */
    private const RIGHT = 192.0;

    /** The left margin of the page in millimetres. */
    private const LEFT = 18.0;

    /**
     * Render a document.
     *
     * @param array<string,mixed> $doc the document row and its relations
     */
    public static function render(array $doc): string
    {
        $profile = is_array($doc['profile'] ?? null) ? $doc['profile'] : [];
        $customer = is_array($doc['customer'] ?? null) ? $doc['customer'] : [];
        $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];

        $kind = strtoupper((string) ($doc['kind'] ?? 'invoice'));
        $title = match ($kind) {
            'RECEIPT' => 'RECEIPT',
            'QUOTE'   => 'QUOTE',
            default   => 'INVOICE',
        };

        $currency = (string) ($doc['currency'] ?? 'NGN');
        $subunits = max(1, Settings::settingInt(self::SETTING_SUBUNITS, null, 100));

        $pdf = new PdfWriter($title . ' ' . (string) ($doc['number'] ?? ''), (string) ($profile['name'] ?? 'JiSo'));
        $pdf->addPage();

        /* -- the header band ------------------------------------------------ */
        $pdf->rect(0, 0, 210, 34, [0.96, 0.97, 0.98]);
        $pdf->text((string) ($profile['name'] ?? 'Business'), self::LEFT, 13, 16, true);
        $pdf->textWrapped((string) ($profile['tagline'] ?? ''), self::LEFT, 19, 9, 100);

        $addressLines = self::addressLines($profile);
        $y = 24;
        foreach (array_slice($addressLines, 0, 2) as $line) {
            $pdf->text($line, self::LEFT, $y, 8);
            $y += 3.6;
        }

        $pdf->text($title, 128, 14, 20, true);
        $pdf->text((string) ($doc['number'] ?? ''), 128, 21, 9);
        $pdf->text('Issued ' . (string) ($doc['issue_date'] ?? ''), 128, 26, 8);
        if (!empty($doc['due_date'])) {
            $pdf->text('Due ' . (string) $doc['due_date'], 128, 29.5, 8);
        }

        $pdf->rule(self::LEFT, 38, self::RIGHT, 38, 0.3);

        /* -- who the document is for --------------------------------------- */
        $pdf->text('BILL TO', self::LEFT, 46, 8, true);
        $pdf->text((string) ($customer['name'] ?? 'Walk-in customer'), self::LEFT, 53, 11, true);
        $y = 58;
        foreach (array_slice(self::addressLines($customer), 0, 3) as $line) {
            $pdf->text($line, self::LEFT, $y, 8);
            $y += 3.6;
        }
        if (!empty($customer['phone'])) {
            $pdf->text((string) $customer['phone'], self::LEFT, $y, 8);
        }
        if (!empty($customer['tax_id'])) {
            $pdf->text('Tax id: ' . (string) $customer['tax_id'], self::LEFT, $y + 3.6, 8);
        }

        /* -- the tax identity of the seller -------------------------------- */
        $sellerLines = [];
        if (!empty($profile['tax_id'])) {
            $sellerLines[] = 'Tax id: ' . (string) $profile['tax_id'];
        }
        if (!empty($profile['registration_number'])) {
            $sellerLines[] = 'Registration no: ' . (string) $profile['registration_number'];
        }
        $y = 46;
        foreach ($sellerLines as $line) {
            $pdf->text($line, 128, $y, 8);
            $y += 3.6;
        }
        if (!empty($profile['phone'])) {
            $pdf->text((string) $profile['phone'], 128, $y, 8);
        }
        if (!empty($profile['email'])) {
            $pdf->text((string) $profile['email'], 128, $y + 3.6, 8);
        }

        /* -- the table of line items ---------------------------------------- */
        $tableTop = 76;
        $pdf->rect(self::LEFT, $tableTop, self::RIGHT - self::LEFT, 8, [0.92, 0.94, 0.96]);
        $pdf->text('DESCRIPTION', self::LEFT + 3, $tableTop + 5.4, 8, true);
        $pdf->text('QTY', 118, $tableTop + 5.4, 8, true);
        $pdf->text('PRICE', 140, $tableTop + 5.4, 8, true);
        $pdf->text('AMOUNT', self::RIGHT - 3 - $pdf->widthOf('AMOUNT', 8, true), $tableTop + 5.4, 8, true);

        $rowY = $tableTop + 13;
        $rowY = self::drawItems($pdf, $items, $rowY, $currency, $subunits);

        /* -- the totals ----------------------------------------------------- */
        $totalY = $rowY + 4;
        $pdf->rule(120, $totalY - 3, self::RIGHT, $totalY - 3, 0.2);
        $totalY = self::drawAmount($pdf, 'Subtotal', (int) ($doc['subtotal_units'] ?? 0), $currency, $subunits, $totalY);
        if ((int) ($doc['discount_units'] ?? 0) > 0) {
            $totalY = self::drawAmount($pdf, 'Discount', -((int) $doc['discount_units']), $currency, $subunits, $totalY);
        }
        if ((int) ($doc['tax_units'] ?? 0) > 0 || (int) ($doc['is_taxable'] ?? 0) === 1) {
            $label = (string) ($doc['tax_label'] ?? 'VAT');
            $percent = (float) ($doc['tax_percent'] ?? 0);
            $caption = $percent > 0 ? $label . ' (' . rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.') . '%)' : $label;
            $totalY = self::drawAmount($pdf, $caption, (int) ($doc['tax_units'] ?? 0), $currency, $subunits, $totalY);
        }
        $pdf->text('TOTAL', 120, $totalY + 1, 10, true);
        $total = self::money((int) ($doc['total_units'] ?? 0), $subunits);
        $pdf->text($currency . ' ' . $total, self::RIGHT - $pdf->widthOf($currency . ' ' . $total, 10, true), $totalY + 1, 10, true);
        $totalY += 8;

        if (!empty($doc['payment_method'])) {
            $pdf->text('Paid by ' . (string) $doc['payment_method'], 120, $totalY, 9);
            $totalY += 5;
        }

        /* -- the notes ------------------------------------------------------ */
        if (!empty($doc['notes'])) {
            $totalY = $pdf->textWrapped((string) $doc['notes'], self::LEFT, $totalY + 4, 8, 100);
        }

        /* -- the footer ----------------------------------------------------- */
        $pdf->rule(self::LEFT, 280, self::RIGHT, 280, 0.2);
        $pdf->text('Generated by JiSo', self::LEFT, 285, 8);
        $footer = 'Page 1';
        $pdf->text($footer, self::RIGHT - $pdf->widthOf($footer, 8), 285, 8);

        return $pdf->output();
    }

    /**
     * Draw the line items.
     *
     * @param array<int,array<string,mixed>> $items
     */
    private static function drawItems(PdfWriter $pdf, array $items, float $y, string $currency, int $subunits): float
    {
        if ($items === []) {
            $pdf->text('No items', self::LEFT + 3, $y, 9);
            return $y + 6;
        }

        foreach ($items as $item) {
            $description = (string) ($item['description'] ?? '');
            $quantity = (float) ($item['quantity'] ?? 1);
            $unit = (int) ($item['unit_price_units'] ?? 0);
            $line = (int) ($item['line_total_units'] ?? 0);

            $lines = $pdf->wrap($description, 9, 78);
            $pdf->text($lines[0] ?? '', self::LEFT + 3, $y, 9);
            $extra = count($lines) - 1;
            if ($extra > 0) {
                $offset = 0;
                foreach (array_slice($lines, 1) as $more) {
                    $offset += 4;
                    $pdf->text($more, self::LEFT + 3, $y + $offset, 9);
                }
            }

            $qtyText = $quantity == (int) $quantity ? (string) (int) $quantity : rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.');
            $pdf->text($qtyText, 118, $y, 9);
            $pdf->text(self::money($unit, $subunits), 140, $y, 9);
            $amount = self::money($line, $subunits);
            $pdf->text($amount, self::RIGHT - $pdf->widthOf($amount, 9), $y, 9);

            $y += max(5.5, 4 + ($extra * 4));
        }

        return $y;
    }

    /**
     * Draw one line of the totals block.
     */
    private static function drawAmount(
        PdfWriter $pdf,
        string $label,
        int $units,
        string $currency,
        int $subunits,
        float $y
    ): float {
        $pdf->text($label, 120, $y, 9);
        $value = self::money($units, $subunits);
        $text = $units < 0 ? '-' . $currency . ' ' . ltrim($value, '-') : $currency . ' ' . $value;
        $pdf->text($text, self::RIGHT - $pdf->widthOf($text, 9), $y, 9);
        return $y + 5;
    }

    /**
     * Format an amount of minor units.
     */
    private static function money(int $units, int $subunits): string
    {
        $value = $units / $subunits;
        $formatted = number_format(abs($value), 2, '.', ',');
        return ($units < 0 ? '-' : '') . $formatted;
    }

    /**
     * The address lines of a business or a customer.
     *
     * @param array<string,mixed> $row
     * @return array<int,string>
     */
    private static function addressLines(array $row): array
    {
        $lines = [];
        foreach (['address', 'city'] as $key) {
            if (!empty($row[$key])) {
                $lines[] = (string) $row[$key];
            }
        }
        if (!empty($row['email'])) {
            $lines[] = (string) $row['email'];
        }
        return $lines;
    }
}
