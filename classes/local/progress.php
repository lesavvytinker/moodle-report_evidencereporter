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
 * Learner progress: how far each learner is through the units of each course they're enrolled in, against how far
 * through the enrolment period they are, and a status that flags who needs a nudge: Not started, Inactive, Behind,
 * Overdue, On track or Complete. SQL pieces for the Learner progress report source, keyed on a user enrolment.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class progress {
    /** @var string[] Statuses, most urgent first. */
    public const STATUSES = ['overdue', 'notstarted', 'inactive', 'behind', 'ontrack', 'complete'];

    /**
     * Days without evidence or a visit to the course before a learner counts as inactive.
     *
     * @return int
     */
    public static function inactive_days(): int {
        $days = (int) get_config('report_evidencereporter', 'progressinactivedays');
        return $days > 0 ? $days : 30;
    }

    /**
     * Percentage points behind the time elapsed before a learner counts as behind.
     *
     * @return int
     */
    public static function behind_points(): int {
        $points = get_config('report_evidencereporter', 'progressbehind');
        return ($points === false || $points === '') ? 25 : max(1, (int) $points);
    }

    /**
     * Today at midnight, so the figures are stable through the day.
     *
     * @return int
     */
    public static function now(): int {
        return usergetmidnight(time(), \core_date::get_server_timezone()) + DAYSECS;
    }

    /**
     * SQL pieces for a user enrolment.
     *
     * @param string $ue Alias of user_enrolments
     * @param string $e Alias of enrol
     * @return string[] total, achieved, lastevidence, lastaccess, start, end, percent, expected, lastactive, status
     */
    public static function sql(string $ue, string $e): array {
        global $DB;
        $units = sms_export::in_list(sms_export::get_unit_ids());
        $now = self::now();
        $inactive = $now - self::inactive_days() * DAYSECS;
        $behind = self::behind_points();
        $course = CONTEXT_COURSE;
        $pathlike = $DB->sql_concat('pcx.path', "'/%'");

        $sql['total'] = "(SELECT COUNT(1) FROM {competency_coursecomp} pcc
                           WHERE pcc.courseid = {$e}.courseid AND pcc.competencyid {$units})";
        $sql['achieved'] = "(SELECT COUNT(1) FROM {competency_usercompcourse} pu
                              JOIN {competency_coursecomp} pcc2 ON pcc2.courseid = pu.courseid
                                   AND pcc2.competencyid = pu.competencyid
                             WHERE pu.userid = {$ue}.userid AND pu.courseid = {$e}.courseid AND pu.proficiency = 1
                                   AND pu.competencyid {$units})";
        $sql['lastevidence'] = "(SELECT MAX(pe.timecreated) FROM {competency_evidence} pe
                                  JOIN {competency_usercomp} puc ON puc.id = pe.usercompetencyid
                                  JOIN {context} pecx ON pecx.id = pe.contextid
                                  JOIN {context} pcx ON pcx.instanceid = {$e}.courseid AND pcx.contextlevel = {$course}
                                 WHERE puc.userid = {$ue}.userid AND (pecx.id = pcx.id OR pecx.path LIKE {$pathlike}))";
        $sql['lastaccess'] = "(SELECT MAX(pla.timeaccess) FROM {user_lastaccess} pla
                                WHERE pla.userid = {$ue}.userid AND pla.courseid = {$e}.courseid)";
        $sql['start'] = "(CASE WHEN {$ue}.timestart > 0 THEN {$ue}.timestart
                               ELSE (SELECT psc.startdate FROM {course} psc WHERE psc.id = {$e}.courseid) END)";
        $sql['end'] = "(CASE WHEN {$ue}.timeend > 0 THEN {$ue}.timeend
                             ELSE (SELECT pec.enddate FROM {course} pec WHERE pec.id = {$e}.courseid) END)";
        $sql['percent'] = "(CASE WHEN {$sql['total']} = 0 THEN 0 ELSE {$sql['achieved']} * 100 / {$sql['total']} END)";
        $sql['expected'] = "(CASE WHEN {$sql['end']} <= {$sql['start']} OR {$sql['end']} = 0 THEN NULL
                                  WHEN {$now} >= {$sql['end']} THEN 100
                                  WHEN {$now} <= {$sql['start']} THEN 0
                                  ELSE ({$now} - {$sql['start']}) * 100 / ({$sql['end']} - {$sql['start']}) END)";
        $sql['lastactive'] = "(CASE WHEN COALESCE({$sql['lastevidence']}, 0) > COALESCE({$sql['lastaccess']}, 0)
                                    THEN {$sql['lastevidence']} ELSE {$sql['lastaccess']} END)";
        $sql['status'] = "(CASE WHEN {$sql['total']} > 0 AND {$sql['achieved']} >= {$sql['total']} THEN 'complete'
                                WHEN {$sql['end']} > 0 AND {$sql['end']} < {$now} THEN 'overdue'
                                WHEN COALESCE({$sql['lastevidence']}, 0) = 0 AND COALESCE({$sql['lastaccess']}, 0) = 0
                                     AND {$sql['start']} < {$inactive} THEN 'notstarted'
                                WHEN COALESCE({$sql['lastactive']}, 0) < {$inactive}
                                     AND {$sql['start']} < {$inactive} THEN 'inactive'
                                WHEN {$sql['expected']} IS NOT NULL AND {$sql['expected']} - {$sql['percent']} >= {$behind}
                                     THEN 'behind'
                                ELSE 'ontrack' END)";
        return $sql;
    }

    /**
     * SQL that is true for a learner's enrolment worth reporting: active, in a course delivering units, holding a
     * gradebook role (learners), and the only row for that learner and course (the first active enrolment).
     *
     * @param string $ue
     * @param string $e
     * @return string
     */
    public static function where_sql(string $ue, string $e): string {
        global $CFG;
        $units = sms_export::in_list(sms_export::get_unit_ids());
        $roles = array_filter(array_map('intval', explode(',', (string) ($CFG->gradebookroles ?? ''))));
        $rolesql = $roles ? 'IN (' . implode(',', $roles) . ')' : '= -1';
        $course = CONTEXT_COURSE;
        return "{$ue}.status = 0 AND {$e}.status = 0
                AND EXISTS (SELECT 1 FROM {competency_coursecomp} wcc
                             WHERE wcc.courseid = {$e}.courseid AND wcc.competencyid {$units})
                AND EXISTS (SELECT 1 FROM {role_assignments} wra
                              JOIN {context} wcx ON wcx.id = wra.contextid AND wcx.contextlevel = {$course}
                             WHERE wra.userid = {$ue}.userid AND wcx.instanceid = {$e}.courseid AND wra.roleid {$rolesql})
                AND {$ue}.id = (SELECT MIN(wue.id) FROM {user_enrolments} wue
                                  JOIN {enrol} we ON we.id = wue.enrolid
                                 WHERE wue.userid = {$ue}.userid AND we.courseid = {$e}.courseid
                                       AND wue.status = 0 AND we.status = 0)";
    }

    /**
     * Status options, for filters.
     *
     * @return string[]
     */
    public static function get_status_options(): array {
        $options = [];
        foreach (self::STATUSES as $status) {
            $options[$status] = get_string('progress_' . $status, 'report_evidencereporter');
        }
        return $options;
    }
}
