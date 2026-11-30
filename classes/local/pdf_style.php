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
 * The look of the evidence pack's PDFs, to match the evidence summary page: light table lines, shaded header rows,
 * section headings ruled in the site's brand colour. Works within the HTML and CSS that Moodle's PDF library (TCPDF)
 * understands.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pdf_style {
    /** Table lines. */
    const LINE = '#cfd5db';
    /** Shaded header rows and labels. */
    const SOFT = '#f1f3f6';
    /** Group rows. */
    const SOFTER = '#f7f8fa';
    /** Secondary text. */
    const MUTED = '#5f6b76';
    /** Marks a cell that styling leaves alone. */
    const PLAIN = 'class="er-plain"';

    /**
     * The site theme's brand colour, or Moodle's blue.
     *
     * @return string #rrggbb
     */
    public static function accent(): string {
        global $CFG;
        $colour = (string) get_config('theme_' . ($CFG->theme ?? 'boost'), 'brandcolor');
        if (!preg_match('/^#[0-9a-f]{6}$/i', $colour)) {
            $colour = (string) get_config('theme_boost', 'brandcolor');
        }
        return preg_match('/^#[0-9a-f]{6}$/i', $colour) ? strtolower($colour) : '#0f6cbf';
    }

    /**
     * Restyle PDF HTML: light lines on bordered tables, softer shading, ruled headings.
     *
     * @param string $html
     * @return string
     */
    public static function apply(string $html): string {
        $accent = self::accent();
        // Bordered tables: light lines on each cell instead of TCPDF's black frame.
        $html = str_replace('<table border="1"', '<table border="0"', $html);
        $html = preg_replace_callback('/<(td|th)(\s[^>]*)?>/i', function ($m) {
            $attrs = $m[2] ?? '';
            if (strpos($attrs, 'er-plain') !== false) {
                return $m[0];
            }
            $border = 'border:0.4px solid ' . self::LINE . ';'
                . (strtolower($m[1]) === 'th' ? 'background-color:' . self::SOFT . ';font-weight:bold;' : '');
            if (preg_match('/style="([^"]*)"/i', $attrs)) {
                $attrs = preg_replace('/style="([^"]*)"/i', 'style="' . $border . '$1"', $attrs, 1);
            } else {
                $attrs .= ' style="' . $border . '"';
            }
            return '<' . $m[1] . $attrs . '>';
        }, $html);
        $html = str_replace(
            ['background-color:#e9ecef;', 'background-color:#f8f9fa;', 'background-color:#f2f4f7;'],
            ['background-color:' . self::SOFT . ';', 'background-color:' . self::SOFTER . ';', 'background-color:' . self::SOFT
                . ';color:' . self::MUTED . ';'],
            $html
        );
        // Title, and section headings with a rule beneath in the brand colour.
        $html = preg_replace(
            '/<h1>(.*?)<\/h1>/s',
            self::rule($accent, 2) . self::space(4) . '<h1 style="font-size:17pt;color:#1d2125;">$1</h1>',
            $html
        );
        $html = preg_replace_callback('/<h2>(.*?)<\/h2>/s', fn($m) => self::section($m[1]), $html);
        return $html;
    }

    /**
     * A section heading: space above, bold text, a rule in the brand colour beneath.
     *
     * @param string $headinghtml Escaped
     * @return string
     */
    public static function section(string $headinghtml): string {
        return self::space(14) . '<table cellpadding="3" width="100%" nobr="true"><tr><td ' . self::PLAIN
            . ' style="font-size:13pt;font-weight:bold;color:#1d2125;border-bottom:1.2px solid ' . self::accent() . ';">'
            . $headinghtml . '</td></tr></table>' . self::space(6);
    }

    /**
     * Vertical space (TCPDF ignores line breaks straight after a table).
     *
     * @param float $points
     * @return string
     */
    public static function space(float $points): string {
        return '<table cellpadding="0" width="100%"><tr><td ' . self::PLAIN . ' style="font-size:' . $points
            . 'pt;line-height:1;">&nbsp;</td></tr></table>';
    }

    /**
     * A full-width coloured rule.
     *
     * @param string $colour
     * @param float $height In points
     * @return string
     */
    public static function rule(string $colour, float $height): string {
        return '<table cellpadding="0" width="100%"><tr><td ' . self::PLAIN . ' style="background-color:' . $colour
            . ';font-size:' . $height . 'pt;line-height:1;">&nbsp;</td></tr></table>';
    }
}
