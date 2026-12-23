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

use stdClass;

/**
 * Import a filled-in review sheet ({@see review_sheet}) into a draft pre-use review: each check's answer and notes,
 * and each finding (with an action it's an improvement, without one a strength). Rows are matched by their check ID;
 * nothing is guessed. A preview shows what each row would do before anything is saved, and the sheet is kept with the
 * review as a supporting document. Answers that change mean any validator who confirmed must confirm again.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_import {
    /**
     * Read a filled-in review sheet and work out what each row would do.
     *
     * @param string $content The file's content: the Excel workbook, or a CSV (comma, semicolon or tab separated)
     * @param stdClass $validation A draft pre-use review
     * @return stdClass {checks: stdClass[] (number, check, current, currentnotes, response, notes, status, message),
     *     findings: stdClass[] (number, check, type, finding, action, status, message), error: string, warning: string,
     *     signoff: string[] (from a workbook), signer: stdClass|null (the external validator who signed), signmessage}
     */
    public static function preview(string $content, stdClass $validation): stdClass {
        global $DB;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $result = (object) ['checks' => [], 'findings' => [], 'error' => '', 'warning' => '', 'signoff' => [],
            'signer' => null, 'signmessage' => ''];
        if (review_workbook::is_workbook($content)) {
            $book = review_workbook::read($content);
            $lines = $book->lines;
            $result->signoff = $book->signoff;
            if (!$lines) {
                $result->error = $str('rimportnoreview');
                return $result;
            }
        } else {
            $lines = findings_import::read_csv($content);
        }
        if (count($lines) < 2) {
            $result->error = $str('rimportempty');
            return $result;
        }
        $header = array_map(fn($h) => \core_text::strtolower(trim((string) $h)), array_shift($lines));
        $col = [];
        foreach (review_sheet::headings() as $key => $heading) {
            $col[$key] = array_search(\core_text::strtolower($heading), $header, true);
        }
        if ($col['checkid'] === false || $col['answer'] === false) {
            $result->error = $str('rimportcolumns', (object) ['checkid' => $str('rsheetcheckid'),
                'answer' => $str('rsheetanswer')]);
            return $result;
        }
        $cell = fn(array $line, string $key) => $col[$key] === false ? '' : trim((string) ($line[$col[$key]] ?? ''));

        $current = validation::get_checks((int) $validation->id);
        $existingfindings = array_map(
            fn($f) => \core_text::strtolower(trim((string) $f->finding)),
            validation::get_findings((int) $validation->id)
        );
        $seen = [];
        $toolchecked = false;
        foreach ($lines as $line) {
            if (!array_filter($line, fn($v) => trim((string) $v) !== '')) {
                continue;
            }
            $number = $cell($line, 'number');
            $checkid = \core_text::strtolower($cell($line, 'checkid'));
            $answer = $cell($line, 'answer');
            $notes = $cell($line, 'notes');
            $finding = $cell($line, 'finding');
            $action = $cell($line, 'action');

            // The sheet must be for this review's tool; a different version is only a warning.
            $toolid = $cell($line, 'toolid');
            if ($toolid !== '' && !$toolchecked) {
                $toolchecked = true;
                if ((int) $toolid !== (int) $validation->cmid) {
                    $result->error = $str('rimportwrongtool');
                    $result->checks = $result->findings = [];
                    return $result;
                }
                $version = $cell($line, 'toolversion');
                $now = trim((string) tool_details::get((int) $validation->cmid)->toolversion);
                if ($version !== $now) {
                    $result->warning = $str('rimportversion', (object) ['sheet' => $version ?: '-', 'now' => $now ?: '-']);
                }
            }

            $known = array_key_exists($checkid, tool_review::CHECKS);
            if (!$known && $checkid !== review_sheet::FINDING_ROW) {
                $result->checks[] = (object) ['number' => $number, 'check' => $checkid, 'current' => '',
                    'currentnotes' => '', 'response' => '', 'notes' => $notes, 'status' => findings_import::ERROR,
                    'message' => $str('rimportunknowncheck', s($checkid))];
                continue;
            }
            if ($known) {
                $existing = $current[$checkid] ?? null;
                $row = (object) ['number' => $number, 'check' => $checkid,
                    'current' => $existing ? (string) $existing->response : '',
                    'currentnotes' => $existing ? (string) $existing->notes : '',
                    'response' => '', 'notes' => $notes, 'status' => findings_import::ERROR, 'message' => ''];
                $result->checks[] = $row;
                if (isset($seen[$checkid])) {
                    $row->message = $str('rimporttwice');
                    continue;
                }
                $seen[$checkid] = true;
                $response = self::response($answer);
                if ($response === null) {
                    $row->message = $str('rimportanswer', s($answer));
                    continue;
                }
                $row->response = $response;
                if ($response === '' && $notes === '') {
                    $row->status = findings_import::SKIP;
                    $row->message = $str('rimportblank');
                } else if ($existing && $existing->response === $response && trim((string) $existing->notes) === $notes) {
                    $row->status = findings_import::SAME;
                } else {
                    $row->status = $existing ? findings_import::CHANGED : findings_import::NEW;
                    if ($response === 'no' && $notes === '') {
                        $row->message = $str('rimportnonotes');
                    }
                }
            }

            // A finding on the row.
            if ($finding === '' && $action === '') {
                continue;
            }
            $text = $known ? terms::str('preusecheck_' . $checkid) . ': ' . $finding : $finding;
            $frow = (object) ['number' => $number, 'check' => $known ? $checkid : '',
                'type' => $action === '' ? 'strength' : 'improvement', 'finding' => $text, 'action' => $action,
                'status' => findings_import::NEW, 'message' => ''];
            if ($finding === '') {
                $frow->status = findings_import::ERROR;
                $frow->message = $str('rimportnofinding');
            } else if (in_array(\core_text::strtolower($text), $existingfindings, true)) {
                $frow->status = findings_import::SAME;
                $frow->message = $str('rimportfindingthere');
            }
            $result->findings[] = $frow;
        }
        if (!$result->checks && !$result->findings) {
            $result->error = $str('rimportempty');
        }
        self::match_signer($result, $validation);
        return $result;
    }

    /**
     * Who signed the workbook: the external validator on the review with that name, when they confirmed the statement.
     * Their confirmation is then recorded for them when the sheet is imported.
     *
     * @param stdClass $result The preview, with signoff
     * @param stdClass $validation
     */
    private static function match_signer(stdClass $result, stdClass $validation): void {
        $str = fn($key, $a = null) => terms::str($key, $a);
        $name = trim((string) ($result->signoff['name'] ?? ''));
        if ($name === '') {
            return;
        }
        if (self::response((string) ($result->signoff['confirm'] ?? '')) !== 'yes') {
            $result->signmessage = $str('rimportsignnotconfirmed', s($name));
            return;
        }
        $matches = array_filter(
            validation::get_validators((int) $validation->id),
            fn($v) => !(int) $v->userid && \core_text::strtolower(trim($v->name)) === \core_text::strtolower($name)
        );
        if (count($matches) !== 1) {
            $result->signmessage = $str('rimportsignnotfound', s($name));
            return;
        }
        $result->signer = reset($matches);
        $result->signmessage = $str('rimportsignfound', (object) ['name' => s($result->signer->name),
            'date' => s((string) ($result->signoff['date'] ?? '-'))]);
    }

    /**
     * An answer as a response: yes, no, na, '' (blank), or null when it isn't one.
     *
     * @param string $answer
     * @return string|null
     */
    public static function response(string $answer): ?string {
        $a = \core_text::strtolower(trim($answer));
        if ($a === '') {
            return '';
        }
        $words = [
            'yes' => ['y', 'yes', 'met', 'true', get_string('yes')],
            'no' => ['n', 'no', 'not met', 'false', get_string('no')],
            'na' => ['na', 'n/a', 'n.a.', 'not applicable'],
        ];
        foreach ($words as $response => $list) {
            $list[] = get_string('preuseresponse_' . $response, 'report_evidencereporter');
            if (in_array($a, array_map(fn($w) => \core_text::strtolower($w), $list), true)) {
                return $response;
            }
        }
        return null;
    }

    /**
     * Save the rows that set or change an answer, and the new findings.
     *
     * @param stdClass $validation
     * @param stdClass $preview From {@see preview()}
     * @return stdClass {checks: int, findings: int}
     */
    public static function apply(stdClass $validation, stdClass $preview): stdClass {
        $counts = (object) ['checks' => 0, 'findings' => 0];
        foreach ($preview->checks as $row) {
            if (in_array($row->status, [findings_import::NEW, findings_import::CHANGED], true)) {
                validation::set_check((int) $validation->id, $row->check, $row->response, $row->notes);
                $counts->checks++;
            }
        }
        foreach ($preview->findings as $row) {
            if ($row->status === findings_import::NEW) {
                validation::add_finding((int) $validation->id, (object) ['type' => $row->type, 'finding' => $row->finding,
                    'action' => $row->action]);
                $counts->findings++;
            }
        }
        return $counts;
    }

    /**
     * How many rows would be saved.
     *
     * @param stdClass $preview
     * @return int
     */
    public static function saving(stdClass $preview): int {
        $saving = 0;
        foreach ($preview->checks as $row) {
            $saving += (int) in_array($row->status, [findings_import::NEW, findings_import::CHANGED], true);
        }
        foreach ($preview->findings as $row) {
            $saving += (int) ($row->status === findings_import::NEW);
        }
        return $saving;
    }

    /**
     * Import the waiting upload: save its answers and findings, and keep the sheet as a supporting document.
     *
     * @param stdClass $validation
     * @return stdClass {checks: int, findings: int, confirmed: string (the validator whose confirmation was recorded)}
     */
    public static function import_pending(stdClass $validation): stdClass {
        validation::require_draft((int) $validation->id);
        $file = findings_import::pending_file((int) $validation->id);
        if (!$file) {
            return (object) ['checks' => 0, 'findings' => 0, 'confirmed' => ''];
        }
        $preview = self::preview($file->get_content(), $validation);
        if ($preview->error !== '') {
            throw new \moodle_exception('importfindingsfailed', 'report_evidencereporter', '', $preview->error);
        }
        $counts = self::apply($validation, $preview);
        $counts->confirmed = '';
        $filename = $file->get_filename();
        validation_documents::add_stored(
            (int) $validation->id,
            $file,
            get_string('rimportfilename', 'report_evidencereporter', userdate(time(), '%Y-%m-%d %H%M', 99, false))
                . ' ' . $file->get_filename()
        );
        $file->delete();
        notifications::ready_to_confirm((int) $validation->id);
        // The validator signed the sheet: record their confirmation of the record as it now is, if it's complete.
        if ($preview->signer && !validation::unanswered(validation::get((int) $validation->id))) {
            validation::confirm((int) $preview->signer->id, get_string(
                'rimportsignnote',
                'report_evidencereporter',
                (object) ['date' => (string) ($preview->signoff['date'] ?? '-'), 'file' => $filename]
            ));
            $counts->confirmed = $preview->signer->name;
        }
        return $counts;
    }
}
