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

declare(strict_types=1);

namespace report_evidencereporter\local;

/**
 * Tests for the header, footer and tables of PDFs.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\pdf_document
 */
final class pdf_document_test extends \advanced_testcase {
    /**
     * The number of pages in a PDF.
     *
     * @param string $pdf
     * @return int
     */
    private function pages(string $pdf): int {
        $this->assertStringStartsWith('%PDF', $pdf);
        return preg_match_all('~/Type /Page\b(?!s)~', $pdf);
    }

    /**
     * A long footer and header take room from every page, and never add a page of their own.
     */
    public function test_header_and_footer(): void {
        $this->resetAfterTest();
        $html = str_repeat('<p>A line of the document.</p>', 150);
        $this->assertSame(1, $this->pages(pdf_document::render('Short', '<p>One line</p>')));
        $before = $this->pages(pdf_document::render('Long', $html));
        $this->assertGreaterThan(2, $before);

        set_config('orgname', 'Example College', 'report_evidencereporter');
        set_config('documentheader', "RTO 99999\nEvidence", 'report_evidencereporter');
        set_config('documentfooter', str_repeat("Address & details\n", 8), 'report_evidencereporter');
        get_file_storage()->create_file_from_string([
            'contextid' => \context_system::instance()->id, 'component' => 'report_evidencereporter', 'filearea' => 'logo',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'logo.png',
        ], base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        set_config('logo', '/logo.png', 'report_evidencereporter');
        $this->assertSame(1, $this->pages(pdf_document::render('Short', '<p>One line</p>')));
        $this->assertSame(1, $this->pages(pdf_document::render('Short', '<p>One line</p>', 'L')));
        $this->assertGreaterThan($before, $this->pages(pdf_document::render('Long', $html)));
        $this->assertDebuggingNotCalled();
    }

    /**
     * Table downloads: text is escaped, the headings repeat, and longer text gets a wider column.
     */
    public function test_table_html(): void {
        $html = pdf_document::table_html('Register', ['a' => 'ID', 'b' => 'Finding'], new \ArrayIterator([
            ['a' => 1, 'b' => 'Some <b>longer</b> text that needs a good deal more room than a number does'],
            ['a' => 2, 'b' => null],
        ]));
        $this->assertStringContainsString('Some &lt;b&gt;longer&lt;/b&gt;', $html);
        $this->assertStringContainsString('<thead>', $html);
        preg_match_all('/<th width="([\d.]+)%"/', $html, $widths);
        $this->assertGreaterThan((float) $widths[1][0], (float) $widths[1][1]);
        $this->assertEqualsWithDelta(100, array_sum($widths[1]), 0.1);
        $this->assertSame(1, $this->pages(pdf_document::render('Empty', pdf_document::table_html('Empty', ['ID'], []), 'L')));
    }
}
