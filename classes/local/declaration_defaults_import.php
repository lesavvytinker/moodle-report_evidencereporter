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

use context;
use stdClass;

/**
 * Import learners' RA and LLN defaults from a CSV file.
 *
 * Columns (header row, any order, case-insensitive): user (matched by email, username or ID number), ra, radetails,
 * lln, llndetails, basis. ra and lln take yes/no (also y/n, 1/0, true/false); blank leaves it not set. Only learners
 * enrolled in the course (or the category's courses) are imported. A row replaces that learner's default here.
 * A template with these columns and one example row can be downloaded ({@see template_rows()}); the example row is
 * rejected if it's left in.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class declaration_defaults_import {
    /** @var string[] Columns read. */
    public const COLUMNS = ['user', 'ra', 'radetails', 'lln', 'llndetails', 'basis'];

    /** @var string The template's example row is recognised by this in its user column (case-insensitive). */
    public const EXAMPLE_MARKER = 'delete-this-example-row';

    /**
     * The downloadable template: the column headings and one example row with dummy data, which says in its own cells
     * that it must be deleted before importing (and is rejected if it isn't).
     *
     * @return array[] Rows of cells, headings first
     */
    public static function template_rows(): array {
        return [
            self::COLUMNS,
            [
                'EXAMPLE-' . self::EXAMPLE_MARKER . '@example.com',
                'yes',
                'EXAMPLE ONLY - DELETE THIS ROW: Extra time (20 minutes) on written tasks',
                'yes',
                'EXAMPLE ONLY - DELETE THIS ROW: Questions read aloud; glossary provided',
                'EXAMPLE ONLY - DELETE THIS ROW BEFORE IMPORTING: Pre-training review, 3 Feb 2027',
            ],
        ];
    }

    /**
     * The template as CSV text.
     *
     * @return string
     */
    public static function template_csv(): string {
        $handle = fopen('php://temp', 'w+');
        foreach (self::template_rows() as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return $csv;
    }

    /**
     * Send the template as a CSV file (ra-lln-defaults-template.csv) and stop.
     */
    public static function download_template(): void {
        $filename = get_string('ddeftemplatefilename', 'report_evidencereporter') . '.csv';
        send_file(self::template_csv(), $filename, 0, 0, true, true, 'text/csv');
    }

    /**
     * Import a file.
     *
     * @param context $context The course or category
     * @param string $content The file
     * @param string $delimiter Delimiter name (see csv_import_reader)
     * @param string $encoding
     * @param string $userfield email, username or idnumber
     * @param stdClass[] $learners userid => user: who may have a default here
     * @return stdClass saved (int), errors (line number => message)
     */
    public static function run(context $context, string $content, string $delimiter, string $encoding, string $userfield,
            array $learners): stdClass {
        global $CFG, $DB;
        require_once($CFG->libdir . '/csvlib.class.php');
        $result = (object) ['saved' => 0, 'errors' => []];
        if (!in_array($userfield, ['email', 'username', 'idnumber'], true)) {
            $userfield = 'email';
        }

        $iid = \csv_import_reader::get_new_iid('report_evidencereporter_ddef');
        $reader = new \csv_import_reader($iid, 'report_evidencereporter_ddef');
        $count = $reader->load_csv_content($content, $encoding, $delimiter);
        if ($count === false) {
            $result->errors[1] = $reader->get_error();
            return $result;
        }
        $columns = array_map(fn($c) => \core_text::strtolower(trim((string) $c)), $reader->get_columns());
        if (!in_array('user', $columns, true)) {
            $result->errors[1] = get_string('ddefimportnousercolumn', 'report_evidencereporter');
            $reader->cleanup();
            return $result;
        }

        $reader->init();
        $line = 1;
        while ($row = $reader->next()) {
            $line++;
            $data = [];
            foreach ($columns as $index => $name) {
                if (in_array($name, self::COLUMNS, true)) {
                    $data[$name] = trim((string) ($row[$index] ?? ''));
                }
            }
            if (($data['user'] ?? '') === '') {
                $result->errors[$line] = get_string('ddefimportnouser', 'report_evidencereporter');
                continue;
            }
            if (str_contains(\core_text::strtolower($data['user']), self::EXAMPLE_MARKER)) {
                $result->errors[$line] = get_string('ddefimportexample', 'report_evidencereporter');
                continue;
            }
            $users = $DB->get_records('user', [$userfield => $data['user'], 'deleted' => 0], '', 'id', 0, 2);
            if (count($users) !== 1) {
                $result->errors[$line] = get_string(count($users) ? 'ddefimportambiguous' : 'ddefimportunknown',
                    'report_evidencereporter', $data['user']);
                continue;
            }
            $userid = (int) reset($users)->id;
            if (!isset($learners[$userid])) {
                $result->errors[$line] = get_string('ddefimportnotlearner', 'report_evidencereporter', $data['user']);
                continue;
            }
            $values = ['basis' => (string) ($data['basis'] ?? ''), 'radetails' => (string) ($data['radetails'] ?? ''),
                'llndetails' => (string) ($data['llndetails'] ?? '')];
            $bad = false;
            foreach (['ra', 'lln'] as $field) {
                $parsed = self::parse_answer((string) ($data[$field] ?? ''));
                if ($parsed === false) {
                    $result->errors[$line] = get_string('ddefimportbadanswer', 'report_evidencereporter',
                        (object) ['field' => strtoupper($field), 'value' => $data[$field]]);
                    $bad = true;
                    break;
                }
                $values[$field] = $parsed;
            }
            if ($bad) {
                continue;
            }
            if ($values['ra'] === null && $values['lln'] === null) {
                $result->errors[$line] = get_string('ddefimportnothing', 'report_evidencereporter');
                continue;
            }
            $errors = declaration_defaults::validate($values);
            if ($errors) {
                $result->errors[$line] = implode(' ', $errors);
                continue;
            }
            declaration_defaults::save($context, $userid, $values);
            $result->saved++;
        }
        $reader->close();
        $reader->cleanup();
        return $result;
    }

    /**
     * Read a yes/no answer.
     *
     * @param string $value
     * @return int|null|false 1 yes, 0 no, null blank, false unreadable
     */
    public static function parse_answer(string $value) {
        $value = \core_text::strtolower(trim($value));
        if ($value === '') {
            return null;
        }
        if (in_array($value, ['yes', 'y', '1', 'true'], true)) {
            return 1;
        }
        if (in_array($value, ['no', 'n', '0', 'false'], true)) {
            return 0;
        }
        return false;
    }
}
