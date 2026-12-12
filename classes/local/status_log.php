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

use core_competency\evidence;
use stdClass;

/**
 * Status change log: each change in a learner's status for a unit in a course, as the VET Information Standard reports
 * it (status, reason and the date the learner entered it), with when it was recorded. A change is logged when it happens
 * (enrolment, first visit to the course, a rating, a suspension), and the history already in Moodle is filled in once.
 *
 * - Registered: enrolled in the course (activity date: when).
 * - Commenced: first went into the course after enrolling (activity date: the enrolment's start).
 * - Concluded, successful or unsuccessful: the unit rated in the course, each time (activity date: the rating).
 * - Concluded, formal withdrawal: enrolment suspended after commencing. Cancelled: suspended before commencing.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class status_log {
    /** @var string Table. */
    public const TABLE = 'report_evidencereporter_ustat';

    /** @var string[] Statuses, in journey order. */
    public const STATUSES = ['registered', 'commenced', 'concluded', 'cancelled'];

    /** @var string[] Reasons. */
    public const REASONS = ['successful', 'unsuccessful', 'formalwithdrawal', 'notapplicable', 'credittransfer'];

    /** @var array Units delivered by each course, cached for the request. */
    private static array $courseunits = [];

    /**
     * Reset caches (tests).
     */
    public static function reset_cache(): void {
        self::$courseunits = [];
    }

    /**
     * The units (competencies that are units in their framework) linked to a course.
     *
     * @param int $courseid
     * @return int[]
     */
    public static function course_units(int $courseid): array {
        global $DB;
        if (!isset(self::$courseunits[$courseid])) {
            $linked = array_map('intval', $DB->get_fieldset_select(
                'competency_coursecomp',
                'competencyid',
                'courseid = :courseid',
                ['courseid' => $courseid]
            ));
            self::$courseunits[$courseid] = array_values(array_intersect($linked, sms_export::get_unit_ids()));
        }
        return self::$courseunits[$courseid];
    }

    /**
     * Whether the log is kept: SMS export applies (Australian VET) and competencies are on.
     *
     * @return bool
     */
    public static function enabled(): bool {
        return \core_competency\api::is_enabled() && sms_export::is_enabled();
    }

    /**
     * The latest logged change for a learner's unit in a course.
     *
     * @param int $userid
     * @param int $courseid
     * @param int $competencyid
     * @return stdClass|null
     */
    public static function latest(int $userid, int $courseid, int $competencyid): ?stdClass {
        global $DB;
        $records = $DB->get_records(self::TABLE, ['userid' => $userid, 'courseid' => $courseid,
            'competencyid' => $competencyid], 'activitydate DESC, id DESC', '*', 0, 1);
        return $records ? reset($records) : null;
    }

    /**
     * Log a change, unless it's already logged (same status, reason and activity date) or it repeats the latest status.
     *
     * @param int $userid
     * @param int $courseid
     * @param int $competencyid
     * @param string $status
     * @param string $reason
     * @param int $activitydate
     * @param string $source 'event' or 'backfill'
     * @param int $sourceid E.g. the rating's evidence ID
     * @return bool Whether it was logged
     */
    public static function record(
        int $userid,
        int $courseid,
        int $competencyid,
        string $status,
        string $reason,
        int $activitydate,
        string $source = 'event',
        int $sourceid = 0
    ): bool {
        global $DB;
        if (!in_array($status, self::STATUSES, true) || !in_array($reason, self::REASONS, true)) {
            throw new \coding_exception("Unknown status {$status} or reason {$reason}");
        }
        $match = ['userid' => $userid, 'courseid' => $courseid, 'competencyid' => $competencyid, 'status' => $status,
            'reason' => $reason, 'activitydate' => $activitydate];
        if ($DB->record_exists(self::TABLE, $match)) {
            return false;
        }
        // The same rating seen twice (by its event and by the backfill) is a few seconds apart at most.
        if (
            $status === 'concluded' && $DB->record_exists_select(
                self::TABLE,
                'userid = :userid AND courseid = :courseid AND competencyid = :competencyid AND status = :status
                 AND reason = :reason AND activitydate BETWEEN :from AND :to',
                array_diff_key($match, ['activitydate' => 0]) + ['from' => $activitydate - 5, 'to' => $activitydate + 5]
            )
        ) {
            return false;
        }
        // Each rating is its own change, even if it gives the same result; otherwise don't repeat the latest status.
        $latest = self::latest($userid, $courseid, $competencyid);
        if ($latest && $status !== 'concluded' && $latest->status === $status && $latest->reason === $reason) {
            return false;
        }
        $isrpl = in_array($courseid, sms_export::get_rpl_course_ids(), true) ? 1 : 0;
        $DB->insert_record(self::TABLE, (object) ($match + [
            'isrpl' => $isrpl,
            'source' => $source,
            'sourceid' => $sourceid,
            'timecreated' => time(),
        ]));
        return true;
    }

    /**
     * Whether a learner has commenced a unit in a course (a Commenced or Concluded change is logged).
     *
     * @param int $userid
     * @param int $courseid
     * @param int $competencyid
     * @return bool
     */
    public static function has_commenced(int $userid, int $courseid, int $competencyid): bool {
        global $DB;
        return $DB->record_exists_select(
            self::TABLE,
            "userid = :userid AND courseid = :courseid AND competencyid = :competencyid AND status IN ('commenced', 'concluded')",
            ['userid' => $userid, 'courseid' => $courseid, 'competencyid' => $competencyid]
        );
    }

    /**
     * Enrolment start (or when it was made, without a start date) for a learner's enrolment.
     *
     * @param stdClass $ue user_enrolments record
     * @return int
     */
    private static function start_of(stdClass $ue): int {
        return (int) ($ue->timestart ?: $ue->timecreated);
    }

    /**
     * A learner was enrolled: Registered for each unit in the course.
     *
     * @param int $userid
     * @param int $courseid
     * @param int $time
     */
    public static function enrolled(int $userid, int $courseid, int $time): void {
        foreach (self::course_units($courseid) as $competencyid) {
            self::record($userid, $courseid, $competencyid, 'registered', 'notapplicable', $time);
        }
    }

    /**
     * A learner went into the course: Commenced for each unit not commenced yet (activity date: the enrolment's start).
     *
     * @param int $userid
     * @param int $courseid
     */
    public static function visited(int $userid, int $courseid): void {
        global $DB;
        $units = self::course_units($courseid);
        if (!$units) {
            return;
        }
        $ue = $DB->get_records_sql(
            "SELECT ue.* FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
              WHERE ue.userid = :userid AND e.courseid = :courseid AND ue.status = :active
           ORDER BY ue.timecreated",
            ['userid' => $userid, 'courseid' => $courseid, 'active' => ENROL_USER_ACTIVE],
            0,
            1
        );
        if (!$ue) {
            return;
        }
        $start = self::start_of(reset($ue));
        foreach ($units as $competencyid) {
            if (!self::has_commenced($userid, $courseid, $competencyid)) {
                self::record($userid, $courseid, $competencyid, 'commenced', 'notapplicable', $start);
            }
        }
    }

    /**
     * A unit was rated in a course: Concluded, successful or unsuccessful.
     *
     * @param int $userid
     * @param int $courseid
     * @param int $competencyid
     * @param bool $proficient
     * @param int $time
     * @param string $source
     * @param int $sourceid
     */
    public static function rated(
        int $userid,
        int $courseid,
        int $competencyid,
        bool $proficient,
        int $time,
        string $source = 'event',
        int $sourceid = 0
    ): void {
        if (!in_array($competencyid, self::course_units($courseid), true)) {
            return;
        }
        self::record(
            $userid,
            $courseid,
            $competencyid,
            'concluded',
            $proficient && credit_transfer::get($userid, $competencyid) ? 'credittransfer'
                : ($proficient ? 'successful' : 'unsuccessful'),
            $time,
            $source,
            $sourceid
        );
    }

    /**
     * A learner's enrolment was suspended: each unit not yet concluded is Concluded (formal withdrawal) if they had
     * commenced, otherwise Cancelled.
     *
     * @param int $userid
     * @param int $courseid
     * @param int $time
     * @param string $source
     */
    public static function withdrawn(int $userid, int $courseid, int $time, string $source = 'event'): void {
        foreach (self::course_units($courseid) as $competencyid) {
            $latest = self::latest($userid, $courseid, $competencyid);
            if ($latest && in_array($latest->status, ['concluded', 'cancelled'], true)) {
                continue;
            }
            if (self::has_commenced($userid, $courseid, $competencyid)) {
                self::record($userid, $courseid, $competencyid, 'concluded', 'formalwithdrawal', $time, $source);
            } else {
                self::record($userid, $courseid, $competencyid, 'cancelled', 'notapplicable', $time, $source);
            }
        }
    }

    /**
     * Fill in the log from what's already in Moodle: enrolments, visits, every rating of a unit in a course, and
     * suspended enrolments. Safe to run again: changes already logged aren't repeated.
     *
     * @return int Changes logged
     */
    public static function backfill(): int {
        global $DB;
        if (!self::enabled()) {
            return 0;
        }
        $before = $DB->count_records(self::TABLE);
        $units = sms_export::get_unit_ids();
        if (!$units) {
            return 0;
        }
        [$unitsql, $params] = $DB->get_in_or_equal($units, SQL_PARAMS_NAMED, 'u');

        // Enrolments in courses delivering units: registered, commenced if they've been in.
        $rs = $DB->get_recordset_sql(
            "SELECT ue.id, ue.userid, e.courseid, ue.timestart, ue.timecreated, ue.timemodified, ue.status,
                    (SELECT COUNT(1) FROM {user_lastaccess} la WHERE la.userid = ue.userid AND la.courseid = e.courseid) AS visited
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE EXISTS (SELECT 1 FROM {competency_coursecomp} cc WHERE cc.courseid = e.courseid AND cc.competencyid $unitsql)
           ORDER BY ue.timecreated, ue.id",
            $params
        );
        $suspended = [];
        foreach ($rs as $ue) {
            foreach (self::course_units((int) $ue->courseid) as $competencyid) {
                self::record(
                    (int) $ue->userid,
                    (int) $ue->courseid,
                    $competencyid,
                    'registered',
                    'notapplicable',
                    (int) $ue->timecreated,
                    'backfill'
                );
                if ($ue->visited) {
                    self::record(
                        (int) $ue->userid,
                        (int) $ue->courseid,
                        $competencyid,
                        'commenced',
                        'notapplicable',
                        self::start_of($ue),
                        'backfill'
                    );
                }
            }
            if ((int) $ue->status === ENROL_USER_SUSPENDED) {
                $suspended[] = $ue;
            }
        }
        $rs->close();

        // Every rating of a unit in a course.
        $rs = $DB->get_recordset_sql(
            "SELECT e.id, e.timecreated, e.grade, uc.userid, uc.competencyid, ctx.instanceid AS courseid
               FROM {competency_evidence} e
               JOIN {competency_usercomp} uc ON uc.id = e.usercompetencyid
               JOIN {context} ctx ON ctx.id = e.contextid AND ctx.contextlevel = :courselevel
              WHERE e.action = :override AND e.grade IS NOT NULL AND uc.competencyid $unitsql
           ORDER BY e.timecreated, e.id",
            ['courselevel' => CONTEXT_COURSE, 'override' => evidence::ACTION_OVERRIDE] + $params
        );
        $competencies = [];
        foreach ($rs as $rating) {
            $cid = (int) $rating->competencyid;
            $competencies[$cid] ??= new \core_competency\competency($cid);
            $proficient = (bool) $competencies[$cid]->get_proficiency_of_grade((int) $rating->grade);
            self::rated(
                (int) $rating->userid,
                (int) $rating->courseid,
                $cid,
                $proficient,
                (int) $rating->timecreated,
                'backfill',
                (int) $rating->id
            );
        }
        $rs->close();

        // Suspended enrolments: withdrawn (or cancelled) for units not concluded.
        foreach ($suspended as $ue) {
            self::withdrawn((int) $ue->userid, (int) $ue->courseid, (int) $ue->timemodified, 'backfill');
        }
        return $DB->count_records(self::TABLE) - $before;
    }

    /**
     * The quarter a time falls in, as [start, end) timestamps in the user's time zone.
     *
     * @param int $time
     * @param int $offset Quarters to move (-1: the quarter before)
     * @return int[]
     */
    public static function quarter_bounds(int $time, int $offset = 0): array {
        $date = usergetdate($time);
        $index = (int) floor(($date['mon'] - 1) / 3) + $offset;
        $year = (int) $date['year'] + (int) floor($index / 4);
        $index = (($index % 4) + 4) % 4;
        $start = make_timestamp($year, $index * 3 + 1, 1, 0, 0, 0);
        $endyear = $index === 3 ? $year + 1 : $year;
        $end = make_timestamp($endyear, $index === 3 ? 1 : $index * 3 + 4, 1, 0, 0, 0);
        return [$start, $end];
    }

    /**
     * A quarter's name, e.g. "Q1 2027 (Jan–Mar)".
     *
     * @param int $start
     * @return string
     */
    public static function quarter_name(int $start): string {
        $date = usergetdate($start);
        [, $end] = self::quarter_bounds($start);
        return get_string('quartername', 'report_evidencereporter', [
            'quarter' => (int) floor(($date['mon'] - 1) / 3) + 1,
            'year' => $date['year'],
            'months' => userdate($start, '%b') . '–' . userdate($end - 1, '%b'),
        ]);
    }
}
