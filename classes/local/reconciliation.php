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
 * LMS ↔ SMS reconciliation: compares the unit results Moodle holds (as Unit results for SMS reports them) with a
 * results file exported from the student management system, learner by learner and unit by unit, and lists every
 * difference: results in the SMS with no rating in Moodle, ratings in Moodle not yet in the SMS, and different results.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reconciliation {
    /** @var string Runs table. */
    public const TABLE = 'report_evidencereporter_rec';

    /** @var string Same result in both. */
    public const MATCH = 'match';
    /** @var string Both have a result, and they differ. */
    public const DIFFERENT = 'different';
    /** @var string Rated in Moodle, not in the SMS (or still continuing there). */
    public const NOTINSMS = 'notinsms';
    /** @var string A final result in the SMS with no rating in Moodle behind it. */
    public const SMSONLY = 'smsonly';
    /** @var string The SMS's learner isn't in Moodle. */
    public const NOLEARNER = 'nolearner';
    /** @var string The SMS's unit isn't in Moodle. */
    public const NOUNIT = 'nounit';
    /** @var string[] Statuses, most serious first. */
    public const STATUSES = [self::SMSONLY, self::DIFFERENT, self::NOTINSMS, self::NOLEARNER, self::NOUNIT, self::MATCH];

    /** @var string[] Column roles. */
    public const ROLES = ['learner', 'unit', 'outcome', 'date'];

    /** @var array Header words that suggest each column, lower case. */
    private const SYNONYMS = [
        'learner' => ['client identifier', 'student id', 'studentid', 'student number', 'client id', 'clientid',
            'learner id', 'id number', 'idnumber', 'username', 'email', 'usi'],
        'unit' => ['subject identifier', 'unit code', 'unitcode', 'subject code', 'unit', 'module code', 'competency code',
            'code'],
        'outcome' => ['outcome identifier - national', 'outcome identifier', 'outcome code', 'outcome', 'result code',
            'result', 'status reason', 'status'],
        'date' => ['activity end date', 'end date', 'outcome date', 'result date', 'completion date', 'date'],
    ];

    /** @var string[] Learner fields to match on. */
    public const MATCHFIELDS = ['idnumber', 'username', 'email'];

    /**
     * Read a results file from the SMS.
     *
     * @param string $content CSV, with a header row
     * @param array $headings role => heading typed by the user (optional; found by header words otherwise)
     * @return array [rows (stdClass[]: line, learner, unit, outcome, date), columns (role => heading found), errors]
     */
    public static function read_csv(string $content, array $headings = []): array {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $lines = preg_split('/\r\n|\r|\n/', trim($content));
        if (!$lines || trim($lines[0]) === '') {
            return [[], [], [get_string('recnoheader', 'report_evidencereporter')]];
        }
        $delimiter = substr_count($lines[0], "\t") > substr_count($lines[0], ',') ? "\t"
            : (substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',');
        $header = array_map(fn($h) => trim((string) $h), str_getcsv(array_shift($lines), $delimiter, '"', ''));
        $lower = array_map(fn($h) => \core_text::strtolower($h), $header);
        $columns = [];
        $errors = [];
        foreach (self::ROLES as $role) {
            $index = null;
            $typed = \core_text::strtolower(trim((string) ($headings[$role] ?? '')));
            if ($typed !== '') {
                $found = array_search($typed, $lower, true);
                $index = $found === false ? null : $found;
                if ($index === null) {
                    $errors[] = get_string('recnocolumn', 'report_evidencereporter', $headings[$role]);
                }
            } else {
                foreach (self::SYNONYMS[$role] as $word) {
                    $found = array_search($word, $lower, true);
                    if ($found !== false && !in_array($found, $columns, true)) {
                        $index = $found;
                        break;
                    }
                }
            }
            if ($index !== null) {
                $columns[$role] = $index;
            } else if ($role !== 'date' && $typed === '') {
                $errors[] = get_string(
                    'recnocolumnrole',
                    'report_evidencereporter',
                    get_string('reccolumn_' . $role, 'report_evidencereporter')
                );
            }
        }
        if ($errors) {
            return [[], array_map(fn($i) => $header[$i], $columns), $errors];
        }
        $rows = [];
        foreach ($lines as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, $delimiter, '"', '');
            $value = fn($role) => isset($columns[$role]) ? trim((string) ($cells[$columns[$role]] ?? '')) : '';
            $rows[] = (object) [
                'line' => $n + 2,
                'learner' => $value('learner'),
                'unit' => $value('unit'),
                'outcome' => $value('outcome'),
                'date' => $value('date'),
            ];
        }
        return [$rows, array_map(fn($i) => $header[$i], $columns), []];
    }

    /**
     * Moodle's unit results for learners in courses under a category, as Unit results for SMS reports them: one per
     * learner and unit (a rated result beats an unrated one; the latest rating wins).
     *
     * @param int $categoryid 0 for every course
     * @param string $matchfield A user field, or "profile_field_<shortname>"
     * @return array "learnerkey|UNITCODE" => stdClass userid, learnerkey, name, unitid, unitcode, courseid, outcome, code,
     *     rated
     */
    public static function moodle_results(int $categoryid, string $matchfield): array {
        global $DB;
        $unitids = sms_export::get_unit_ids();
        if (!$unitids) {
            return [];
        }
        $params = [];
        $coursewhere = '';
        if ($categoryid) {
            $category = \core_course_category::get($categoryid, MUST_EXIST, true);
            $categoryids = array_merge([$categoryid], $category->get_all_children_ids());
            [$insql, $params] = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED, 'rcat');
            $coursewhere = "AND c.category {$insql}";
        }
        [$learnersql, $learnerparams] = self::learner_key_sql('u', $matchfield);
        $outcome = sms_export::outcome_sql('ucc');
        $rated = sms_export::rated_time_sql('ucc');
        $commenced = sms_export::commenced_sql('ucc');
        $records = $DB->get_recordset_sql(
            "SELECT ucc.id, ucc.userid, ucc.courseid, ucc.competencyid, comp.idnumber AS unitcode,
                    {$outcome} AS outcome, {$rated} AS rated, {$commenced} AS commenced, {$learnersql} AS learnerkey,
                    u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
               FROM {competency_usercompcourse} ucc
               JOIN {competency} comp ON comp.id = ucc.competencyid
               JOIN {course} c ON c.id = ucc.courseid
               JOIN {user} u ON u.id = ucc.userid AND u.deleted = 0
              WHERE ucc.competencyid " . sms_export::in_list($unitids) . " {$coursewhere}",
            $params + $learnerparams
        );
        $results = [];
        foreach ($records as $r) {
            $learnerkey = self::normalise_key((string) $r->learnerkey);
            $unitcode = self::normalise_unit((string) $r->unitcode);
            if ($learnerkey === '' || $unitcode === '') {
                continue;
            }
            $rated = $r->rated ? (int) $r->rated : 0;
            $key = $learnerkey . '|' . $unitcode;
            $israted = in_array($r->outcome, ['rpl', 'competent', 'notyet'], true);
            if (isset($results[$key])) {
                $existing = $results[$key];
                $existingrated = in_array($existing->outcome, ['rpl', 'competent', 'notyet'], true);
                if ($existingrated && (!$israted || $existing->rated >= $rated)) {
                    continue;
                }
                if (!$existingrated && !$israted && $existing->outcome === 'continuing') {
                    continue;
                }
            }
            $standard = sms_export::standard_for($rated ?: time());
            $results[$key] = (object) [
                'userid' => (int) $r->userid,
                'learnerkey' => $learnerkey,
                'name' => fullname($r),
                'unitid' => (int) $r->competencyid,
                'unitcode' => $unitcode,
                'courseid' => (int) $r->courseid,
                'outcome' => (string) $r->outcome,
                'code' => sms_export::code((string) $r->outcome, $standard, (bool) $r->commenced),
                'rated' => $rated,
            ];
        }
        $records->close();
        return $results;
    }

    /**
     * Compare an SMS results file with Moodle.
     *
     * @param stdClass[] $smsrows From {@see read_csv()}
     * @param int $categoryid Moodle courses to compare with (0 for all)
     * @param string $matchfield
     * @return stdClass[] status, learnerkey, name, userid, unitcode, smsoutcome, smsdate, smsline, moodleoutcome (label),
     *     moodlecode, rated, courseid, unitid; most serious first
     */
    public static function compare(array $smsrows, int $categoryid, string $matchfield): array {
        $moodle = self::moodle_results($categoryid, $matchfield);
        $learners = [];
        $units = [];
        foreach ($moodle as $m) {
            $learners[$m->learnerkey] = true;
            $units[$m->unitcode] = true;
        }
        // Learners and units Moodle knows even without a result yet.
        $known = self::known_learners($matchfield, array_map(fn($r) => self::normalise_key($r->learner), $smsrows));
        $allunits = self::known_units();

        $result = [];
        $seen = [];
        foreach ($smsrows as $row) {
            $learnerkey = self::normalise_key($row->learner);
            $unitcode = self::normalise_unit($row->unit);
            if ($learnerkey === '' || $unitcode === '') {
                continue;
            }
            $key = $learnerkey . '|' . $unitcode;
            $m = $moodle[$key] ?? null;
            $seen[$key] = true;
            $smsfinal = !self::is_continuing($row->outcome);
            if ($m) {
                $moodlefinal = in_array($m->outcome, ['rpl', 'competent', 'notyet', 'withdrawn'], true);
                if (self::same_code($row->outcome, $m->code) || (!$moodlefinal && !$smsfinal)) {
                    $status = self::MATCH;
                } else if ($moodlefinal && !$smsfinal) {
                    $status = self::NOTINSMS;
                } else if (
                    !in_array($m->outcome, ['rpl', 'competent', 'notyet'], true) && $smsfinal
                        && $m->outcome !== 'withdrawn'
                ) {
                    $status = self::SMSONLY;
                } else {
                    $status = self::DIFFERENT;
                }
            } else if (!isset($learners[$learnerkey]) && !isset($known[$learnerkey])) {
                $status = self::NOLEARNER;
            } else if (!isset($units[$unitcode]) && !isset($allunits[$unitcode])) {
                $status = self::NOUNIT;
            } else {
                $status = $smsfinal ? self::SMSONLY : self::MATCH;
            }
            $result[] = self::line($status, $learnerkey, $unitcode, $row, $m, $known[$learnerkey] ?? null);
        }
        // Rated in Moodle, missing from the SMS file (only for learners the file covers).
        $filelearners = [];
        foreach ($smsrows as $row) {
            $filelearners[self::normalise_key($row->learner)] = true;
        }
        foreach ($moodle as $key => $m) {
            if (isset($seen[$key]) || !isset($filelearners[$m->learnerkey])) {
                continue;
            }
            if (in_array($m->outcome, ['rpl', 'competent', 'notyet'], true)) {
                $result[] = self::line(self::NOTINSMS, $m->learnerkey, $m->unitcode, null, $m, null);
            }
        }
        $order = array_flip(self::STATUSES);
        usort($result, fn($a, $b) => [$order[$a->status], $a->name, $a->learnerkey, $a->unitcode]
            <=> [$order[$b->status], $b->name, $b->learnerkey, $b->unitcode]);
        return $result;
    }

    /**
     * Count each status.
     *
     * @param stdClass[] $lines
     * @return int[] status => count
     */
    public static function totals(array $lines): array {
        $totals = array_fill_keys(self::STATUSES, 0);
        foreach ($lines as $line) {
            $totals[$line->status]++;
        }
        return $totals;
    }

    /**
     * Record a run, for the log of reconciliations done.
     *
     * @param int $categoryid
     * @param string $filename
     * @param string $content The uploaded file
     * @param int[] $totals
     * @return int
     */
    public static function log_run(int $categoryid, string $filename, string $content, array $totals): int {
        global $DB, $USER;
        return (int) $DB->insert_record(self::TABLE, (object) [
            'userid' => (int) $USER->id,
            'categoryid' => $categoryid,
            'filename' => \core_text::substr($filename, 0, 255),
            'sha256' => hash('sha256', $content),
            'totals' => json_encode($totals),
            'timecreated' => time(),
        ]);
    }

    /**
     * Past runs, newest first.
     *
     * @param int $limit
     * @return stdClass[]
     */
    public static function get_runs(int $limit = 20): array {
        global $DB;
        return array_values($DB->get_records(self::TABLE, null, 'timecreated DESC, id DESC', '*', 0, $limit));
    }

    /**
     * Whether an SMS outcome means the unit is still going (no final result): blank, AVETMISS 70, or VET Information
     * Standard Registered / Commenced.
     *
     * @param string $outcome
     * @return bool
     */
    public static function is_continuing(string $outcome): bool {
        $token = self::token($outcome);
        return $token === '' || $token === '70' || in_array($token, ['registered', 'commenced', 'continuing'], true)
            || self::same_code($outcome, sms_export::code('continuing'));
    }

    /**
     * Whether an SMS outcome is the same as a Moodle code: equal ignoring case and spaces, or the same leading code
     * ("20 - Competency achieved" is 20).
     *
     * @param string $sms
     * @param string $code
     * @return bool
     */
    public static function same_code(string $sms, string $code): bool {
        $a = \core_text::strtolower(trim($sms));
        $b = \core_text::strtolower(trim($code));
        if ($b === '') {
            return false;
        }
        return $a === $b || self::token($sms) === self::token($code);
    }

    /**
     * The leading code of an outcome: its first word, or the part before " - ".
     *
     * @param string $value
     * @return string
     */
    private static function token(string $value): string {
        $value = \core_text::strtolower(trim($value));
        if (preg_match('/^([a-z0-9]+)(\s*[-–:]|\s|$)/u', $value, $m)) {
            return $m[1];
        }
        return $value;
    }

    /**
     * A learner identifier, trimmed and lower case.
     *
     * @param string $value
     * @return string
     */
    private static function normalise_key(string $value): string {
        return \core_text::strtolower(trim($value));
    }

    /**
     * A unit code, trimmed, upper case, without spaces.
     *
     * @param string $value
     * @return string
     */
    private static function normalise_unit(string $value): string {
        return \core_text::strtoupper(preg_replace('/\s+/', '', $value));
    }

    /**
     * SQL for a user's matching value.
     *
     * @param string $alias User table alias
     * @param string $matchfield
     * @param string $suffix For a second copy in the same query
     * @return array [sql, params]
     */
    private static function learner_key_sql(string $alias, string $matchfield, string $suffix = ''): array {
        if (str_starts_with($matchfield, 'profile_field_')) {
            $shortname = substr($matchfield, strlen('profile_field_'));
            return ["(SELECT d{$suffix}.data FROM {user_info_data} d{$suffix}
                        JOIN {user_info_field} f{$suffix} ON f{$suffix}.id = d{$suffix}.fieldid
                       WHERE d{$suffix}.userid = {$alias}.id AND f{$suffix}.shortname = :recfield{$suffix})",
                ["recfield{$suffix}" => $shortname]];
        }
        $field = in_array($matchfield, self::MATCHFIELDS, true) ? $matchfield : 'idnumber';
        return ["{$alias}.{$field}", []];
    }

    /**
     * Moodle users matching learner identifiers in the file.
     *
     * @param string $matchfield
     * @param string[] $keys
     * @return stdClass[] learnerkey => user (id, name)
     */
    private static function known_learners(string $matchfield, array $keys): array {
        global $DB;
        $keys = array_values(array_unique(array_filter($keys)));
        $known = [];
        [$selectsql, $params] = self::learner_key_sql('u', $matchfield);
        [$wheresql, $whereparams] = self::learner_key_sql('u', $matchfield, 'w');
        foreach (array_chunk($keys, 500) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'rkey');
            $records = $DB->get_records_sql(
                "SELECT u.id, {$selectsql} AS learnerkey, u.firstname, u.lastname, u.firstnamephonetic,
                        u.lastnamephonetic, u.middlename, u.alternatename
                   FROM {user} u
                  WHERE u.deleted = 0 AND LOWER({$wheresql}) {$insql}",
                $params + $whereparams + $inparams
            );
            foreach ($records as $r) {
                $known[self::normalise_key((string) $r->learnerkey)] = (object) ['id' => (int) $r->id, 'name' => fullname($r)];
            }
        }
        return $known;
    }

    /**
     * Unit codes Moodle knows.
     *
     * @return bool[] code => true
     */
    private static function known_units(): array {
        global $DB;
        $codes = [];
        $unitids = sms_export::get_unit_ids();
        foreach (array_chunk($unitids, 500) as $chunk) {
            foreach ($DB->get_fieldset_select('competency', 'idnumber', 'id ' . sms_export::in_list($chunk)) as $code) {
                $codes[self::normalise_unit((string) $code)] = true;
            }
        }
        return $codes;
    }

    /**
     * A comparison line.
     *
     * @param string $status
     * @param string $learnerkey
     * @param string $unitcode
     * @param stdClass|null $row SMS row
     * @param stdClass|null $m Moodle result
     * @param stdClass|null $user Moodle user found by identifier
     * @return stdClass
     */
    private static function line(
        string $status,
        string $learnerkey,
        string $unitcode,
        ?stdClass $row,
        ?stdClass $m,
        ?stdClass $user
    ): stdClass {
        return (object) [
            'status' => $status,
            'learnerkey' => $learnerkey,
            'name' => $m->name ?? ($user->name ?? ''),
            'userid' => $m->userid ?? ($user->id ?? 0),
            'unitcode' => $unitcode,
            'smsoutcome' => $row->outcome ?? '',
            'smsdate' => $row->date ?? '',
            'smsline' => $row->line ?? 0,
            'moodleoutcome' => $m ? sms_export::label($m->outcome) : '',
            'moodlecode' => $m->code ?? '',
            'rated' => $m->rated ?? 0,
            'courseid' => $m->courseid ?? 0,
            'unitid' => $m->unitid ?? 0,
        ];
    }
}
