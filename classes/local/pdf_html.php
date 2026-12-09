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
 * Turns HTML another plugin shows on screen into simple HTML for a PDF, keeping its structure.
 *
 * Headings, paragraphs, lists and tables are kept, so a table of criteria stays one row per criterion.
 * Images, icons, buttons, forms and scripts are dropped, links become their text, and all attributes go
 * except table spans. Text can be passed through a callback (e.g. identity redaction).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pdf_html {
    /** @var string[] Elements removed with everything inside them. */
    const DROP = ['script', 'style', 'img', 'svg', 'button', 'form', 'input', 'select', 'textarea', 'noscript',
        'video', 'audio', 'iframe', 'object', 'embed'];

    /** @var string[] Elements kept (without attributes, apart from table spans). */
    const KEEP = ['p', 'br', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'strong', 'b', 'em'];

    /** @var string[] Headings, all written as bold paragraphs so they don't outweigh the record's own headings. */
    const HEADINGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    /** @var string[] Block containers that become a line break boundary. */
    const BLOCKS = ['div', 'section', 'article', 'header', 'footer', 'dl', 'dt', 'dd'];

    /**
     * Clean HTML for the PDF.
     *
     * @param string $html
     * @param callable|null $text Applied to every piece of text, e.g. fn(string $t): string => $identity->text($t).
     * @return string
     */
    public static function clean(string $html, ?callable $text = null): string {
        if (trim($html) === '') {
            return '';
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8"?><div id="pdfhtmlroot">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('pdfhtmlroot');
        if (!$root) {
            return '';
        }
        $out = self::children($root, $text);
        // Tidy: no empty paragraphs, no runs of breaks, none at the start or end.
        $out = preg_replace('#<p>(\s|&nbsp;|<br>)*</p>#', '', $out);
        $out = preg_replace('#(<br>\s*){3,}#', '<br><br>', $out);
        return preg_replace('#^(\s*<br>)+|(<br>\s*)+$#', '', trim($out));
    }

    /**
     * Render a node's children.
     *
     * @param \DOMNode $node
     * @param callable|null $text
     * @return string
     */
    private static function children(\DOMNode $node, ?callable $text): string {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::node($child, $text);
        }
        return $out;
    }

    /**
     * Render one node.
     *
     * @param \DOMNode $node
     * @param callable|null $text
     * @return string
     */
    private static function node(\DOMNode $node, ?callable $text): string {
        if ($node instanceof \DOMText) {
            $value = preg_replace('/\s+/u', ' ', $node->nodeValue);
            if (trim($value) === '') {
                return $value === '' ? '' : ' ';
            }
            return s($text ? $text($value) : $value);
        }
        if (!$node instanceof \DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);
        $class = ' ' . $node->getAttribute('class') . ' ';
        // Screen-only bits: hidden text for screen readers, icons, accessibility-only labels.
        if (
            in_array($tag, self::DROP, true) || strpos($class, ' sr-only ') !== false
                || strpos($class, ' visually-hidden ') !== false || strpos($class, ' icon ') !== false
                || $node->getAttribute('aria-hidden') === 'true'
        ) {
            return '';
        }
        $inner = self::children($node, $text);
        if ($tag === 'i') {
            // Usually an icon font; keep it only when it holds words.
            return trim($inner) === '' ? '' : '<em>' . $inner . '</em>';
        }
        if (in_array($tag, self::HEADINGS, true)) {
            return '<p><strong>' . trim($inner) . '</strong></p>';
        }
        if ($tag === 'br') {
            return '<br>';
        }
        if (in_array($tag, self::KEEP, true)) {
            if ($tag === 'table') {
                return '<table border="1" cellpadding="4" width="100%">' . $inner . '</table>';
            }
            $attrs = '';
            if ($tag === 'td' || $tag === 'th') {
                foreach (['colspan', 'rowspan'] as $span) {
                    $value = (int) $node->getAttribute($span);
                    if ($value > 1) {
                        $attrs .= ' ' . $span . '="' . $value . '"';
                    }
                }
                // Group rows (a single cell across the table) read as a heading.
                if ($tag === 'th' || (int) $node->getAttribute('colspan') > 1) {
                    $attrs .= ' style="background-color:#e9ecef;font-weight:bold;"';
                }
                $inner = preg_replace('#^(\s*<br>)+|(<br>\s*)+$#', '', trim($inner));
                return '<' . $tag . $attrs . '>' . $inner . '</' . $tag . '>';
            }
            if ($tag === 'li' || $tag === 'p') {
                $inner = preg_replace('#^(\s*<br>)+|(<br>\s*)+$#', '', trim($inner));
            }
            return '<' . $tag . '>' . $inner . '</' . $tag . '>';
        }
        if (in_array($tag, self::BLOCKS, true)) {
            $inner = trim($inner);
            return $inner === '' ? '' : '<br>' . $inner . '<br>';
        }
        // Links, spans, badges and anything else: just their text.
        return $inner;
    }
}
