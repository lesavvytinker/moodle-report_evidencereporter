<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace report_evidencereporter\local;

/**
 * Every PDF the plugin makes: the organisation's logo, name and header text at the top of each page; its footer text and
 * the page number at the bottom of each page.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pdf_document {
    /** Left and right margins, in mm. */
    const SIDE = 15;
    /** From the edge of the page to the header or footer, in mm. */
    const EDGE = 8;
    /** Between the header or footer and the content, in mm. */
    const GAP = 5;
    /** Logo height, in mm. */
    const LOGOHEIGHT = 14;
    /** The logo's widest, in mm. */
    const LOGOWIDTH = 60;
    /** Width kept for the page number, in mm. */
    const NUMBERWIDTH = 30;

    /**
     * Render HTML to a PDF. Images are removed: they need a logged-in browser.
     *
     * @param string $title
     * @param string $html
     * @param string $orientation P (portrait) or L (landscape)
     * @return string PDF bytes
     */
    public static function render(string $title, string $html, string $orientation = 'P'): string {
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');
        $pdf = new \pdf($orientation === 'L' ? 'L' : 'P');
        $pdf->SetTitle($title);
        $pdf->SetAuthor(branding::get_orgname());
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $padding = $pdf->getCellPaddings();
        $pdf->setCellPaddings(0, 0, 0, 0);
        $logo = branding::get_logo();
        $logo = $logo ? $logo->get_content() : '';
        $width = $pdf->getPageWidth() - 2 * self::SIDE;

        // The header and footer are as tall as their text needs, and the content keeps clear of both.
        $pdf->SetFont('freesans', '', 8);
        $headerheight = 0.5 + max(
            $logo !== '' ? self::LOGOHEIGHT : 0,
            $pdf->getStringHeight($logo !== '' ? $width - self::LOGOWIDTH - self::GAP : $width, self::header_text())
        );
        $pdf->SetFont('freesans', '', 7.5);
        $footerheight = 0.5 + $pdf->getStringHeight($width - self::NUMBERWIDTH, branding::get_footer() ?: ' ');
        $pdf->SetMargins(self::SIDE, self::EDGE + $headerheight + self::GAP, self::SIDE);
        $pdf->SetAutoPageBreak(true, self::EDGE + $footerheight + self::GAP);

        $pdf->SetFont('freesans', '', 9);
        $pdf->setCellPaddings($padding['L'], $padding['T'], $padding['R'], $padding['B']);
        $pdf->AddPage();
        $html = preg_replace('/<img[^>]*>/i', '', $html);
        // The main font has no tick.
        $html = str_replace('✓', '<span style="font-family:freeserif;">✓</span>', $html);
        $pdf->writeHTML($html);

        // Added once the number of pages is known.
        $pages = $pdf->getNumPages();
        $pdf->setCellPaddings(0, 0, 0, 0);
        for ($page = 1; $page <= $pages; $page++) {
            // Going to a page turns automatic page breaks back on, and the footer is below where they happen.
            $pdf->setPage($page);
            $pdf->SetAutoPageBreak(false);
            self::header($pdf, $logo, $headerheight, $width);
            self::footer($pdf, $footerheight, $width, $page, $pages);
        }
        return $pdf->Output('', 'S');
    }

    /**
     * Download a table as a PDF (landscape), in place of Moodle's own PDF download, which has no header or footer.
     *
     * @param string $filename Without an extension
     * @param string[] $columns Headings
     * @param iterable $rows Each an array of plain text, in the order of the columns
     */
    public static function download_table(string $filename, array $columns, iterable $rows): void {
        \core\session\manager::write_close();
        send_file(
            self::render($filename, self::table_html($filename, $columns, $rows), 'L'),
            clean_filename($filename) . '.pdf',
            0,
            0,
            true,
            true,
            'application/pdf'
        );
    }

    /**
     * Download data in the format chosen: as Moodle does, except PDF, which gets the header and footer.
     *
     * @param string $filename Without an extension
     * @param string $format
     * @param string[] $columns Headings
     * @param iterable $rows Each an array of plain text, in the order of the columns
     */
    public static function download_data(string $filename, string $format, array $columns, iterable $rows): void {
        if ($format === 'pdf') {
            self::download_table($filename, $columns, $rows);
        } else {
            \core\dataformat::download_data($filename, $format, $columns, $rows);
        }
    }

    /**
     * A title and a table, with wider columns for longer text.
     *
     * @param string $title
     * @param string[] $columns
     * @param iterable $rows
     * @return string
     */
    public static function table_html(string $title, array $columns, iterable $rows): string {
        $columns = array_values($columns);
        $weights = array_map(fn($heading) => self::weight((string) $heading), $columns);
        $body = '';
        foreach ($rows as $row) {
            $body .= '<tr nobr="true">';
            foreach (array_values((array) $row) as $i => $value) {
                $value = (string) $value;
                $weights[$i] = max($weights[$i] ?? 0, self::weight($value));
                $body .= '<td width="@' . $i . '@">' . nl2br(s($value)) . '</td>';
            }
            $body .= '</tr>';
        }
        $head = '';
        foreach ($columns as $i => $heading) {
            $head .= '<th width="@' . $i . '@">' . s($heading) . '</th>';
        }
        $total = array_sum($weights) ?: 1;
        $widths = [];
        foreach ($weights as $i => $weight) {
            $widths['@' . $i . '@'] = round(100 * $weight / $total, 2) . '%';
        }
        $size = count($columns) > 9 ? '6.5pt' : '8pt';
        $table = preg_replace_callback(
            '/width="(@\d+@)"/',
            fn($m) => 'width="' . $widths[$m[1]] . '"',
            '<table border="1" cellpadding="3" width="100%" style="font-size:' . $size . ';"><thead><tr>' . $head
                . '</tr></thead><tbody>' . $body . '</tbody></table>'
        );
        return pdf_style::apply('<h1>' . s($title) . '</h1>' . $table);
    }

    /**
     * How wide a column needs to be for a value, compared with the others.
     *
     * @param string $value
     * @return float
     */
    private static function weight(string $value): float {
        $longestword = max(array_map([\core_text::class, 'strlen'], preg_split('/\s+/', $value)));
        return max(5, min(18, $longestword), min(40, 2.5 * sqrt(\core_text::strlen($value))));
    }

    /**
     * The organisation's name and header text.
     *
     * @return string Plain text
     */
    public static function header_text(): string {
        return trim(branding::get_orgname() . "\n" . branding::get_header());
    }

    /**
     * Draw the header on the current page: the logo on the left and the text on the right, or the text alone.
     *
     * @param \pdf $pdf
     * @param string $logo Image data, '' when there's none
     * @param float $height
     * @param float $width
     */
    private static function header(\pdf $pdf, string $logo, float $height, float $width): void {
        $left = self::SIDE;
        if ($logo !== '') {
            try {
                // Fitted in its box, on the left.
                $box = [self::SIDE, self::EDGE, self::LOGOWIDTH, self::LOGOHEIGHT];
                $pdf->Image('@' . $logo, ...[...$box, '', '', '', true, 300, '', false, false, 0, 'LM']);
            } catch (\Throwable $e) {
                debugging('Evidence Reporter: the logo could not be added to a PDF: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
            $left += self::LOGOWIDTH + self::GAP;
            $width -= self::LOGOWIDTH + self::GAP;
        }
        $pdf->SetFont('freesans', '', 8);
        $pdf->SetTextColor(85, 85, 85);
        self::text($pdf, self::header_text(), $left, self::EDGE, $width, $height, $logo !== '' ? 'R' : 'L', 'M');
    }

    /**
     * Draw the footer on the current page: the footer text, with the page number at the bottom right.
     *
     * @param \pdf $pdf
     * @param float $height
     * @param float $width
     * @param int $page
     * @param int $pages
     */
    private static function footer(\pdf $pdf, float $height, float $width, int $page, int $pages): void {
        $top = $pdf->getPageHeight() - self::EDGE - $height;
        $right = self::SIDE + $width;
        $pdf->Line(self::SIDE, $top - 1.5, $right, $top - 1.5, ['width' => 0.15, 'color' => [207, 213, 219]]);
        $pdf->SetFont('freesans', '', 7.5);
        $pdf->SetTextColor(85, 85, 85);
        $textwidth = $width - self::NUMBERWIDTH;
        self::text($pdf, branding::get_footer(), self::SIDE, $top, $textwidth, $height, 'L', 'T');
        $number = get_string('pdfpagenumber', 'report_evidencereporter', ['page' => $page, 'pages' => $pages]);
        self::text($pdf, $number, $right - self::NUMBERWIDTH, $top, self::NUMBERWIDTH, $height, 'R', 'B');
    }

    /**
     * Write text in a box on the current page.
     *
     * @param \pdf $pdf
     * @param string $text Plain text
     * @param float $x
     * @param float $y
     * @param float $width
     * @param float $height
     * @param string $align L or R
     * @param string $valign T, M or B
     */
    private static function text(
        \pdf $pdf,
        string $text,
        float $x,
        float $y,
        float $width,
        float $height,
        string $align,
        string $valign
    ): void {
        $pdf->MultiCell($width, $height, $text, 0, $align, false, 1, $x, $y, true, 0, false, true, $height, $valign);
    }
}
