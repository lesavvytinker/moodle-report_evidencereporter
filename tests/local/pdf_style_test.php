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

#[\PHPUnit\Framework\Attributes\CoversClass(pdf_style::class)]
/**
 * Tests for the evidence pack's PDF styling.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\pdf_style
 */
final class pdf_style_test extends \advanced_testcase {
    /**
     * Light cell lines replace the black frame, header cells are shaded, headings are ruled in the theme's colour and
     * kept with what follows; cells marked plain are left alone.
     */
    public function test_apply(): void {
        $this->resetAfterTest();
        set_config('brandcolor', '#AA3300', 'theme_boost');
        $html = pdf_style::apply('<h2>Section</h2><table border="1"><tr><th>Head</th><td style="color:red;">Cell</td>'
            . '<td ' . pdf_style::PLAIN . '>Plain</td></tr></table>');
        $this->assertStringNotContainsString('border="1"', $html);
        $this->assertStringContainsString('<th style="border:0.4px solid ' . pdf_style::LINE . ';background-color:', $html);
        $this->assertStringContainsString('<td style="border:0.4px solid ' . pdf_style::LINE . ';color:red;">Cell', $html);
        $this->assertStringContainsString('<td class="er-plain">Plain', $html);
        $this->assertStringContainsString('nobr="true"', $html);
        $this->assertStringContainsString('border-bottom:1.2px solid #aa3300;">Section', $html);
        $this->assertStringNotContainsString('<h2>', $html);

        set_config('brandcolor', 'not a colour', 'theme_boost');
        $this->assertSame('#0f6cbf', pdf_style::accent());
    }
}
