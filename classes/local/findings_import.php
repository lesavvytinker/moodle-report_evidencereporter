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
 * Import a validator's findings: the sample register from a sample download, with the Validator findings and
 * Judgement confirmed? columns filled in, read back into a validation's judgements.
 *
 * Rows are matched by their number (#) in the register, checked against the unit; nothing is guessed. A preview shows
 * what each row would do before anything is saved, and the file is kept with the validation as the source.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class findings_import {
    /** @var string File area for the registers imported into a validation (item id: the validation). */
    public const FILEAREA = 'findingsimport';
    /** @var string Folder in the file area for an upload waiting to be imported. */
    public const PENDING = '/pending/';

    /** @var string A row sets a decision where there was none. */
    public const NEW = 'new';
    /** @var string A row changes the decision already recorded. */
    public const CHANGED = 'changed';
    /** @var string A row matches what's already recorded. */
    public const SAME = 'same';
    /** @var string A row has nothing to import (left blank, or swapped out of the sample). */
    public const SKIP = 'skip';
    /** @var string A row can't be imported; the message says why. */
    public const ERROR = 'error';

    /**
     * Read a filled-in sample register and work out what each row would do.
     *
     * @param string $content The file's content (CSV, comma, semicolon or tab separated; UTF-8, with or without BOM)
     * @param stdClass $validation A validation made from a sample
     * @return stdClass {rows: stdClass[] (number, sitemid, unit, current, judgement, comment, status, message),
     *     error: string ('' when the file could be read)}
     */
    public static function preview(string $content, stdClass $validation): stdClass {
        global $DB;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $result = (object) ['rows' => [], 'error' => ''];
        $lines = self::read_csv($content);
        if (count($lines) < 2) {
            $result->error = $str('importfindingsempty');
            return $result;
        }
        $header = array_map(fn($h) => \core_text::strtolower(trim((string) $h)), array_shift($lines));
        // The register may have been downloaded in another profile's wording.
        $find = function (string $key) use ($header) {
            foreach (terms::every_wording($key) as $text) {
                $at = array_search(\core_text::strtolower($text), $header, true);
                if ($at !== false) {
                    return $at;
                }
            }
            return false;
        };
        $col = [
            'number' => array_search('#', $header, true),
            'unit' => $find('term_unit'),
            'findings' => $find('samplefindings'),
            'confirmed' => $find('sampleconfirmed'),
        ];
        if ($col['number'] === false || $col['findings'] === false || $col['confirmed'] === false) {
            $result->error = $str('importfindingscolumns', (object) ['findings' => $str('samplefindings'),
                'confirmed' => $str('sampleconfirmed')]);
            return $result;
        }

        // The register numbers every judgement in the sample, swapped-out ones included, in the order drawn.
        $items = sampling::get_items((int) $validation->sampleid);
        $judgements = validation::get_judgements((int) $validation->id);
        $units = [];
        $seen = [];
        foreach ($lines as $line) {
            if (!array_filter($line, fn($v) => trim((string) $v) !== '')) {
                continue;
            }
            $number = trim((string) ($line[$col['number']] ?? ''));
            $answer = \core_text::strtolower(trim((string) ($line[$col['confirmed']] ?? '')));
            $comment = trim((string) ($line[$col['findings']] ?? ''));
            $row = (object) ['number' => $number, 'sitemid' => 0, 'unit' => '', 'current' => '', 'judgement' => '',
                'comment' => $comment, 'status' => self::ERROR, 'message' => ''];
            $result->rows[] = $row;

            $item = ctype_digit($number) ? ($items[(int) $number - 1] ?? null) : null;
            if (!$item) {
                $row->message = $str('importfindingsnorow', s($number));
                continue;
            }
            if (isset($seen[$number])) {
                $row->message = $str('importfindingstwice', s($number));
                continue;
            }
            $seen[$number] = true;
            $units[$item->competencyid] ??= $DB->get_record(
                'competency',
                ['id' => $item->competencyid],
                'id, shortname, idnumber'
            );
            $row->unit = $units[$item->competencyid] ? scope::unit_label($units[$item->competencyid]) : '';
            $fileunit = $col['unit'] === false ? '' : trim((string) ($line[$col['unit']] ?? ''));
            if ($fileunit !== '' && $fileunit !== $row->unit) {
                $row->message = $str('importfindingsunit', (object) ['file' => s($fileunit), 'sample' => s($row->unit)]);
                continue;
            }
            $row->sitemid = (int) $item->id;
            $existing = $judgements[(int) $item->id] ?? null;
            $row->current = $existing ? (string) $existing->judgement : '';

            if ($item->removed) {
                $row->status = self::SKIP;
                $row->message = $str('importfindingsswapped');
                continue;
            }
            if ($answer === '' && $comment === '') {
                $row->status = self::SKIP;
                $row->message = $str('importfindingsblank');
                continue;
            }
            if (in_array($answer, ['y', 'yes', 'true', '1', 'agree'], true)) {
                $row->judgement = $comment === '' ? 'agree' : 'agreenotes';
            } else if (in_array($answer, ['n', 'no', 'false', '0', 'disagree'], true)) {
                if ($comment === '') {
                    $row->message = $str('importfindingsnoreason');
                    continue;
                }
                $row->judgement = 'disagree';
            } else {
                $row->message = $str('importfindingsanswer', s($answer));
                continue;
            }
            if (!$existing) {
                $row->status = self::NEW;
            } else if ($existing->judgement === $row->judgement && trim((string) $existing->notes) === $comment) {
                $row->status = self::SAME;
            } else {
                $row->status = self::CHANGED;
            }
        }
        if (!$result->rows) {
            $result->error = $str('importfindingsempty');
        }
        return $result;
    }

    /**
     * Save the rows that set or change a decision. Rows in error are left out, as are blank and swapped-out rows.
     *
     * @param stdClass $validation
     * @param stdClass $preview From {@see preview()}
     * @return int How many judgements were saved
     */
    public static function apply(stdClass $validation, stdClass $preview): int {
        $count = 0;
        foreach ($preview->rows as $row) {
            if (in_array($row->status, [self::NEW, self::CHANGED], true)) {
                validation::set_judgement((int) $validation->id, (int) $row->sitemid, $row->judgement, $row->comment);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Read CSV text: strips a BOM, works out the separator from the header (comma, semicolon or tab).
     *
     * @param string $content
     * @return array[] Lines of cells
     */
    public static function read_csv(string $content): array {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = \core_text::convert($content, 'windows-1252', 'utf-8');
        }
        $first = strtok($content, "\n") ?: '';
        $counts = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
        arsort($counts);
        $separator = (string) array_key_first($counts);
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        $lines = [];
        while (($line = fgetcsv($handle, 0, $separator, '"', '')) !== false) {
            $lines[] = $line;
        }
        fclose($handle);
        return $lines;
    }

    /**
     * The upload waiting to be imported, if any.
     *
     * @param int $validationid
     * @return \stored_file|null
     */
    public static function pending_file(int $validationid): ?\stored_file {
        $files = get_file_storage()->get_directory_files(
            \context_system::instance()->id,
            'report_evidencereporter',
            self::FILEAREA,
            $validationid,
            self::PENDING,
            false,
            false
        );
        return $files ? reset($files) : null;
    }

    /**
     * Keep an upload as the file waiting to be imported (replacing any earlier one).
     *
     * @param int $validationid
     * @param int $draftitemid Draft area with the file
     * @return \stored_file|null
     */
    public static function set_pending(int $validationid, int $draftitemid): ?\stored_file {
        global $USER;
        self::clear_pending($validationid);
        $fs = get_file_storage();
        $usercontext = \context_user::instance($USER->id);
        $drafts = $fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false);
        $draft = $drafts ? reset($drafts) : null;
        if (!$draft) {
            return null;
        }
        return $fs->create_file_from_storedfile([
            'contextid' => \context_system::instance()->id,
            'component' => 'report_evidencereporter',
            'filearea' => self::FILEAREA,
            'itemid' => $validationid,
            'filepath' => self::PENDING,
            'filename' => $draft->get_filename(),
        ], $draft);
    }

    /**
     * Forget the upload waiting to be imported.
     *
     * @param int $validationid
     */
    public static function clear_pending(int $validationid): void {
        if ($file = self::pending_file($validationid)) {
            $file->delete();
        }
    }

    /**
     * Import the waiting upload: save its decisions and keep the file with the validation as the source of the findings.
     *
     * @param stdClass $validation
     * @return int How many judgements were saved
     */
    public static function import_pending(stdClass $validation): int {
        $file = self::pending_file((int) $validation->id);
        if (!$file) {
            return 0;
        }
        $preview = self::preview($file->get_content(), $validation);
        if ($preview->error !== '') {
            throw new \moodle_exception('importfindingsfailed', 'report_evidencereporter', '', $preview->error);
        }
        $count = self::apply($validation, $preview);
        $fs = get_file_storage();
        $base = userdate(time(), '%Y-%m-%d %H%M', 99, false) . ' ' . $file->get_filename();
        $name = $base;
        for (
            $n = 2; $fs->file_exists(
                $file->get_contextid(),
                'report_evidencereporter',
                self::FILEAREA,
                (int) $validation->id,
                '/',
                $name
            ); $n++
        ) {
            $name = $n . ' ' . $base;
        }
        $fs->create_file_from_storedfile(['filepath' => '/', 'filename' => $name], $file);
        $file->delete();
        notifications::ready_to_confirm((int) $validation->id);
        return $count;
    }

    /**
     * Registers imported into a validation, oldest first.
     *
     * @param int $validationid
     * @return \stored_file[]
     */
    public static function imported_files(int $validationid): array {
        return array_values(get_file_storage()->get_directory_files(
            \context_system::instance()->id,
            'report_evidencereporter',
            self::FILEAREA,
            $validationid,
            '/',
            false,
            false,
            'filename'
        ));
    }
}
