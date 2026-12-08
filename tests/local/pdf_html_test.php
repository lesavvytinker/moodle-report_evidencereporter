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

#[\PHPUnit\Framework\Attributes\CoversClass(pdf_html::class)]
/**
 * Tests for cleaning other plugins' HTML for the attempt record PDF.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\pdf_html
 */
final class pdf_html_test extends \basic_testcase {
    /**
     * Tables stay tables (one row per criterion), lists stay lists, icons and links go.
     */
    public function test_keeps_structure(): void {
        $html = '<ul><li><div><img class="icon" alt="file.pdf" src="x.png"> <a href="https://example.com/f">file.pdf</a> '
            . '<span>7 December 2026</span></div></li></ul>'
            . '<h5 class="mt-3">Mapping</h5><table class="generaltable"><tr><th colspan="2">KE Knowledge evidence</th></tr>'
            . '<tr><td>KE1 Designers</td><td><span class="badge">Not claimed</span></td></tr>'
            . '<tr><td>KE4 Sources</td><td>file.pdf</td></tr></table><button>Map</button><script>x()</script>';
        $out = pdf_html::clean($html);

        $this->assertStringContainsString('<ul><li>file.pdf 7 December 2026</li></ul>', $out);
        $this->assertStringContainsString('<p><strong>Mapping</strong></p>', $out);
        $this->assertStringContainsString('<table border="1"', $out);
        $this->assertStringContainsString('<th colspan="2"', $out);
        $this->assertStringContainsString('<tr><td>KE1 Designers</td><td>Not claimed</td></tr>', $out);
        $this->assertStringContainsString('<tr><td>KE4 Sources</td><td>file.pdf</td></tr>', $out);
        $this->assertStringNotContainsString('<img', $out);
        $this->assertStringNotContainsString('<a ', $out);
        $this->assertStringNotContainsString('Map<', $out);
        $this->assertStringNotContainsString('x()', $out);
        $this->assertStringNotContainsString('class=', $out);
    }

    /**
     * Text goes through the callback (identity redaction) and is escaped.
     */
    public function test_text_callback(): void {
        $out = pdf_html::clean('<p>Jane Citizen & <em>Jane</em></p>', fn(string $t): string => str_replace('Jane', 'Learner', $t));
        $this->assertSame('<p>Learner Citizen &amp; <em>Learner</em></p>', $out);
    }

    /**
     * Empty or icon-only HTML gives nothing.
     */
    public function test_empty(): void {
        $this->assertSame('', pdf_html::clean(''));
        $this->assertSame('', pdf_html::clean('<div><i class="fa fa-file"></i><img src="x.png"></div>'));
    }
}
