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

use cm_info;
use stdClass;

/**
 * The review sheet for a pre-use review: one row per check, with the question and the tool's facts to look at, and
 * columns for the validator's answer, notes, finding and the action needed, then rows for any other findings. It's
 * what goes to an external validator with the blank assessor guide and the mapping matrix, and it's read back into
 * the review by {@see review_import}.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_sheet {
    /** @var string[] Columns, as language string keys, in order. */
    public const COLUMNS = ['number' => 'rsheetnumber', 'check' => 'rsheetcheck', 'question' => 'rsheetquestion',
        'facts' => 'rsheetfacts', 'answer' => 'rsheetanswer', 'notes' => 'rsheetnotes', 'finding' => 'rsheetfinding',
        'action' => 'rsheetaction', 'checkid' => 'rsheetcheckid', 'toolid' => 'rsheettoolid',
        'toolversion' => 'rsheettoolversion'];
    /** @var string Check ID on a row for a finding that isn't about one check. */
    public const FINDING_ROW = 'finding';
    /** @var int Blank rows for other findings. */
    public const FINDING_ROWS = 5;

    /**
     * The column headings, by column.
     *
     * @return string[]
     */
    public static function headings(): array {
        return array_map(fn($key) => get_string($key, 'report_evidencereporter'), self::COLUMNS);
    }

    /**
     * The sheet's rows (without the heading), filled in with a draft review's answers when one is given.
     *
     * @param cm_info $cm
     * @param stdClass|null $validation
     * @return array[] Rows, by column
     */
    public static function rows(cm_info $cm, ?stdClass $validation = null): array {
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
        $facts = tool_review::facts($cm);
        $checks = $validation ? validation::get_checks((int) $validation->id) : [];
        $version = trim((string) tool_details::get((int) $cm->id)->toolversion);
        $rows = [];
        $n = 0;
        foreach (tool_review::CHECKS as $check => $keys) {
            $lines = [];
            foreach ($keys as $key) {
                if (empty($facts[$key])) {
                    continue;
                }
                $f = $facts[$key];
                $value = (string) $f['value'];
                if ($f['ok'] === false) {
                    $value .= ' (' . $str('preusefactcheck') . ')';
                }
                $lines[] = $f['label'] . ': ' . $value;
                foreach ($f['items'] ?? [] as $item) {
                    $lines[] = '- ' . $item;
                }
            }
            $c = $checks[$check] ?? null;
            $rows[] = [
                'number' => ++$n,
                'check' => $str('preusecheck_' . $check),
                'question' => $str('preusecheck_' . $check . '_desc'),
                'facts' => implode("\n", $lines),
                'answer' => $c && $c->response !== '' ? $str('preuseresponse_' . $c->response) : '',
                'notes' => $c ? (string) $c->notes : '',
                'finding' => '',
                'action' => '',
                'checkid' => $check,
                'toolid' => (int) $cm->id,
                'toolversion' => $version,
            ];
        }
        for ($i = 0; $i < self::FINDING_ROWS; $i++) {
            $rows[] = ['number' => ++$n, 'check' => $str('rsheetotherfinding'), 'question' => $str('rsheetotherquestion'),
                'facts' => '', 'answer' => '', 'notes' => '', 'finding' => '', 'action' => '', 'checkid' => self::FINDING_ROW,
                'toolid' => (int) $cm->id, 'toolversion' => $version];
        }
        return $rows;
    }

    /**
     * The sheet as CSV (UTF-8 with a BOM so spreadsheet programs read it correctly).
     *
     * @param cm_info $cm
     * @param stdClass|null $validation
     * @return string
     */
    public static function csv(cm_info $cm, ?stdClass $validation = null): string {
        $handle = fopen('php://temp', 'r+');
        // Lines end in CRLF for spreadsheet programs; line breaks inside a cell stay as they are.
        fputcsv($handle, array_values(self::headings()), ',', '"', '', "\r\n");
        foreach (self::rows($cm, $validation) as $row) {
            fputcsv($handle, array_values($row), ',', '"', '', "\r\n");
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return "\xEF\xBB\xBF" . $csv;
    }

    /**
     * The sheet's file name.
     *
     * @param cm_info $cm
     * @return string
     */
    public static function filename(cm_info $cm): string {
        $version = trim((string) tool_details::get((int) $cm->id)->toolversion);
        return clean_filename(get_string('rsheet', 'report_evidencereporter') . ' - ' . $cm->get_formatted_name()
            . ($version !== '' ? ' ' . $version : '') . '.csv');
    }

    /**
     * Links to send with the sheet: the sheet itself, the blank assessor guide (when the tool has one) and the course's
     * mapping matrix.
     *
     * @param cm_info $cm
     * @return \moodle_url[] sheet (the Excel workbook), csv, guide (may be null), mapping
     */
    public static function links(cm_info $cm): array {
        return [
            'sheet' => new \moodle_url('/report/evidencereporter/validation.php', ['action' => 'reviewsheet',
                'cmid' => $cm->id]),
            'csv' => new \moodle_url('/report/evidencereporter/validation.php', ['action' => 'reviewsheet',
                'cmid' => $cm->id, 'format' => 'csv']),
            'guide' => assessor_guide::supports($cm->modname)
                ? new \moodle_url('/report/evidencereporter/assessorguide.php', ['cmid' => $cm->id, 'download' => 1]) : null,
            'mapping' => new \moodle_url('/report/evidencereporter/mapping.php', ['courseid' => $cm->course]),
        ];
    }
}
