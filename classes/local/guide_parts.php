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
 * Pieces shared by the blank assessment tools: label rows, tick boxes, signature lines, unit names, clean HTML.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait guide_parts {
    /**
     * The units (top-level competencies) the given competencies belong to, with their frameworks.
     *
     * @param int[] $competencyids
     * @return string[]
     */
    protected function units(array $competencyids): array {
        global $DB;
        $competencyids = array_values(array_unique($competencyids));
        if (!$competencyids) {
            return [];
        }
        $roots = [];
        foreach ($DB->get_records_list('competency', 'id', $competencyids, '', 'id, path') as $competency) {
            $path = array_values(array_filter(explode('/', (string) $competency->path), fn($id) => (int) $id > 0));
            $roots[] = $path ? (int) $path[0] : (int) $competency->id;
        }
        $roots = array_values(array_unique($roots));
        $sql = "SELECT c.id, c.idnumber, c.shortname, cf.shortname AS framework
                  FROM {competency} c
                  JOIN {competency_framework} cf ON cf.id = c.competencyframeworkid
                 WHERE c.id IN (" . implode(',', $roots) . ")
              ORDER BY cf.shortname, c.sortorder, c.idnumber";
        $units = [];
        foreach ($DB->get_records_sql($sql) as $unit) {
            $name = format_string($unit->shortname, true, ['escape' => false]);
            $units[] = (trim((string) $unit->idnumber) !== '' && $unit->idnumber !== $name ? $unit->idnumber . ' ' : '')
                . $name . ' (' . format_string($unit->framework, true, ['escape' => false]) . ')';
        }
        return $units;
    }

    /**
     * A label and value row.
     *
     * @param string $label
     * @param string|int $valuehtml
     * @return string
     */
    protected function row(string $label, $valuehtml): string {
        return '<tr><td width="30%" style="background-color:#f2f4f7;"><strong>' . s($label) . '</strong></td>'
            . '<td width="70%">' . $valuehtml . '</td></tr>';
    }

    /**
     * A signature row: declaration, name, signature, date.
     *
     * @param string $declaration
     * @return string
     */
    protected function signature_row(string $declaration): string {
        return '<tr><td colspan="3" width="100%"><small>' . s($declaration) . '</small></td></tr>'
            . '<tr><td width="40%">' . s(get_string('name')) . ':<br><br></td>'
            . '<td width="40%">' . s(get_string('signature', 'report_evidencereporter')) . ':<br><br></td>'
            . '<td width="20%">' . s(get_string('date')) . ':<br><br></td></tr>';
    }

    /**
     * Tick boxes for the two results.
     *
     * @param string $sat
     * @param string $nys
     * @param string $separator
     * @return string
     */
    protected function boxes(string $sat, string $nys, string $separator = '&nbsp;&nbsp;&nbsp;'): string {
        $box = '<span style="font-size:11pt;">&#9633;</span> ';
        return $box . s($sat) . $separator . $box . s($nys);
    }

    /**
     * A plain-text value, or "Not set".
     *
     * @param string $value
     * @return string HTML
     */
    protected function value(string $value): string {
        return $value !== '' ? s($value) : $this->notset();
    }

    /**
     * Several lines of plain text, or "Not set".
     *
     * @param string $value
     * @return string HTML
     */
    protected function text(string $value): string {
        return $value !== '' ? nl2br(s($value)) : $this->notset();
    }

    /**
     * "Not set", greyed.
     *
     * @return string HTML
     */
    protected function notset(): string {
        return '<span style="color:#999999;">' . s(get_string('notset', 'report_evidencereporter')) . '</span>';
    }

    /**
     * HTML that the PDF renderer copes with: images become a note, scripts and media go.
     *
     * @param string $html
     * @return string
     */
    protected function clean(string $html): string {
        $html = preg_replace(
            '/<img[^>]*>/i',
            '<em>[' . s(get_string('imagenote', 'report_evidencereporter')) . ']</em>',
            $html
        );
        $html = preg_replace('#<(script|style|video|audio|iframe|object)\b[^>]*>.*?</\1>#is', '', $html);
        // Paragraph margins leave large gaps in table cells: use line breaks instead.
        $html = preg_replace(['#<p\b[^>]*>#i', '#</p>#i'], ['', '<br>'], $html);
        return preg_replace('#^(\s*<br\s*/?>)+|(<br\s*/?>\s*)+$#i', '', trim($html));
    }
}
