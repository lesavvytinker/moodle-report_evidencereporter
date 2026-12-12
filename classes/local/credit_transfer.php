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
 * Credit transfer: a unit the learner already holds from another RTO (or an earlier enrolment), recognised without
 * assessment. Recording one keeps the details (who issued it, when it was achieved, how it was verified) and rates the
 * unit Competent in the course, so Moodle and the SMS export both treat it as done; Unit results for SMS reports it as
 * credit transfer (AVETMISS 60, VET Information Standard "Credit transfer applied").
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class credit_transfer {
    /** @var string Table. */
    public const TABLE = 'report_evidencereporter_ct';

    /** @var string[] How the credit was verified. */
    public const VERIFIED = ['usi', 'statement', 'other'];

    /**
     * Record a credit transfer and rate the unit Competent in the course.
     *
     * @param int $courseid
     * @param int $userid
     * @param int $unitid
     * @param array $details issuer, achieved (timestamp), verified (one of VERIFIED), note
     * @return int Record ID
     */
    public static function grant(int $courseid, int $userid, int $unitid, array $details): int {
        global $DB, $USER;
        if (!in_array($unitid, array_map(fn($u) => (int) $u->id, marking::get_units($courseid)), true)) {
            throw new \moodle_exception('ctnotunit', 'report_evidencereporter');
        }
        $verified = in_array($details['verified'] ?? '', self::VERIFIED, true) ? $details['verified'] : 'other';
        $now = time();
        $record = (object) [
            'userid' => $userid,
            'competencyid' => $unitid,
            'courseid' => $courseid,
            'issuer' => trim((string) ($details['issuer'] ?? '')),
            'achieved' => (int) ($details['achieved'] ?? 0),
            'verified' => $verified,
            'note' => trim((string) ($details['note'] ?? '')),
            'recordedby' => (int) $USER->id,
            'timemodified' => $now,
        ];
        if ($existing = $DB->get_record(self::TABLE, ['userid' => $userid, 'competencyid' => $unitid])) {
            $record->id = $existing->id;
            $DB->update_record(self::TABLE, $record);
            $id = (int) $existing->id;
        } else {
            $record->timecreated = $now;
            $id = (int) $DB->insert_record(self::TABLE, $record);
        }

        // Rate it Competent in the course, with the details as the note, unless it already is.
        $course = get_course($courseid);
        $ucc = \core_competency\api::get_user_competency_in_course($courseid, $userid, $unitid);
        if (!$ucc->get('proficiency')) {
            [$grade] = (new \core_competency\competency($unitid))->get_default_grade();
            \core_competency\api::grade_competency_in_course($course, $userid, $unitid, $grade, self::note($record));
        }
        return $id;
    }

    /**
     * Remove a credit transfer record. The unit's rating stays (rate it again in the course to change it); the SMS
     * export then reports it as Competency achieved.
     *
     * @param int $id
     */
    public static function remove(int $id): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['id' => $id]);
    }

    /**
     * The credit transfer for a learner's unit, if any.
     *
     * @param int $userid
     * @param int $unitid
     * @return stdClass|null
     */
    public static function get(int $userid, int $unitid): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['userid' => $userid, 'competencyid' => $unitid]) ?: null;
    }

    /**
     * Credit transfers for a learner, by unit ID.
     *
     * @param int $userid
     * @return stdClass[]
     */
    public static function for_user(int $userid): array {
        global $DB;
        $result = [];
        foreach ($DB->get_records(self::TABLE, ['userid' => $userid]) as $record) {
            $result[(int) $record->competencyid] = $record;
        }
        return $result;
    }

    /**
     * Credit transfers recorded in a course.
     *
     * @param int $courseid
     * @return stdClass[]
     */
    public static function for_course(int $courseid): array {
        global $DB;
        return array_values($DB->get_records(self::TABLE, ['courseid' => $courseid], 'timecreated DESC'));
    }

    /**
     * SQL that is true when the learner holds a credit transfer for the unit.
     *
     * @param string $useridfield
     * @param string $competencyidfield
     * @return string
     */
    public static function exists_sql(string $useridfield, string $competencyidfield): string {
        return "EXISTS (SELECT 1 FROM {" . self::TABLE . "} ctx
                         WHERE ctx.userid = {$useridfield} AND ctx.competencyid = {$competencyidfield})";
    }

    /**
     * The details in a sentence, for the rating's note and documents.
     *
     * @param stdClass $record
     * @return string
     */
    public static function note(stdClass $record): string {
        $a = (object) [
            'issuer' => $record->issuer !== '' ? $record->issuer : get_string('ctissuerunknown', 'report_evidencereporter'),
            'achieved' => $record->achieved ? userdate((int) $record->achieved, get_string('strftimedatefullshort', 'langconfig'))
                : get_string('ctdateunknown', 'report_evidencereporter'),
            'verified' => get_string('ctverified_' . $record->verified, 'report_evidencereporter'),
        ];
        $text = get_string('ctsummary', 'report_evidencereporter', $a);
        return $record->note !== '' ? $text . ' ' . $record->note : $text;
    }
}
