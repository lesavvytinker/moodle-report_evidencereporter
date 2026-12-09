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

/**
 * Unit results for a student management system (SMS): which courses are RPL courses, which competencies are units,
 * the outcome of each learner's unit in a course, its outcome code and dates in the format the SMS imports.
 *
 * Outcome, in order:
 * 1. Rated proficient in an RPL course: RPL granted (AVETMISS 51).
 * 2. Rated proficient: Competency achieved (20).
 * 3. Rated not proficient: Competency not achieved (30).
 * 4. Not rated, and the learner's enrolment in the course (or their account) is suspended: Withdrawn (40).
 * 5. Otherwise: Continuing (70).
 * The codes can be changed in the settings, for an SMS that uses its own.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sms_export {
    /** @var string[] Outcome keys, in the order they are worked out. */
    public const OUTCOMES = ['rpl', 'competent', 'notyet', 'withdrawn', 'continuing'];

    /** @var string[] Default codes (AVETMISS outcome identifiers). */
    public const DEFAULT_CODES = [
        'rpl' => '51',
        'competent' => '20',
        'notyet' => '30',
        'withdrawn' => '40',
        'continuing' => '70',
    ];

    /** @var string[] Date format settings => strftime format. */
    public const DATEFORMATS = [
        'dmy' => '%d/%m/%Y',
        'ymd' => '%Y-%m-%d',
        'ddmmyyyy' => '%d%m%Y',
        'dmydash' => '%d-%m-%Y',
    ];

    /** @var int[]|null Cached unit IDs. */
    private static ?array $unitids = null;

    /** @var int[]|null Cached RPL course IDs. */
    private static ?array $rplcourseids = null;

    /**
     * Reset caches (tests).
     */
    public static function reset_cache(): void {
        self::$unitids = null;
        self::$rplcourseids = null;
    }

    /**
     * Every framework's units (as the marking page sees them).
     *
     * @return int[]
     */
    public static function get_unit_ids(): array {
        global $DB;
        if (self::$unitids === null) {
            $ids = [];
            foreach ($DB->get_fieldset_select('competency_framework', 'id', '1 = 1') as $frameworkid) {
                foreach (marking::framework_units((int) $frameworkid) as $unit) {
                    $ids[] = (int) $unit->id;
                }
            }
            self::$unitids = $ids;
        }
        return self::$unitids;
    }

    /**
     * Courses that count as RPL courses: any course with an assignment using RPL evidence submissions, and any course
     * whose short name contains the text in the setting "RPL courses" (if set).
     *
     * @return int[]
     */
    public static function get_rpl_course_ids(): array {
        global $DB;
        if (self::$rplcourseids !== null) {
            return self::$rplcourseids;
        }
        $ids = [];
        $dbman = $DB->get_manager();
        if ($dbman->table_exists('assign_plugin_config')) {
            $ids = $DB->get_fieldset_sql(
                "SELECT DISTINCT a.course
                   FROM {assign} a
                   JOIN {assign_plugin_config} apc ON apc.assignment = a.id
                  WHERE apc.plugin = :plugin AND apc.subtype = :subtype AND apc.name = :name AND apc.value = :value",
                ['plugin' => 'rplevidence', 'subtype' => 'assignsubmission', 'name' => 'enabled', 'value' => '1']
            );
        }
        $pattern = trim((string) get_config('report_evidencereporter', 'smsrplcourses'));
        if ($pattern !== '') {
            $like = $DB->sql_like('shortname', ':pattern', false);
            $ids = array_merge($ids, $DB->get_fieldset_select(
                'course',
                'id',
                $like,
                ['pattern' => '%' . $DB->sql_like_escape($pattern) . '%']
            ));
        }
        self::$rplcourseids = array_values(array_unique(array_map('intval', $ids)));
        return self::$rplcourseids;
    }

    /**
     * SQL "IN (...)" list of integer IDs, safe to inline (IDs are cast to int); "IN (0)" when there are none.
     *
     * @param int[] $ids
     * @return string
     */
    public static function in_list(array $ids): string {
        $ids = array_map('intval', $ids);
        return 'IN (' . ($ids ? implode(',', $ids) : '0') . ')';
    }

    /**
     * SQL that is 1 when the learner's enrolment in the course is suspended (no active enrolment left, but at least one
     * enrolment) or their account is suspended, else 0.
     *
     * @param string $useridfield
     * @param string $courseidfield
     * @return string
     */
    public static function withdrawn_sql(string $useridfield, string $courseidfield): string {
        $active = ENROL_USER_ACTIVE;
        $enabled = ENROL_INSTANCE_ENABLED;
        return "CASE
                  WHEN EXISTS (SELECT 1 FROM {user} wu WHERE wu.id = {$useridfield} AND wu.suspended = 1) THEN 1
                  WHEN EXISTS (SELECT 1 FROM {user_enrolments} wue JOIN {enrol} we ON we.id = wue.enrolid
                                WHERE wue.userid = {$useridfield} AND we.courseid = {$courseidfield})
                   AND NOT EXISTS (SELECT 1 FROM {user_enrolments} wue2 JOIN {enrol} we2 ON we2.id = wue2.enrolid
                                    WHERE wue2.userid = {$useridfield} AND we2.courseid = {$courseidfield}
                                      AND wue2.status = {$active} AND we2.status = {$enabled}) THEN 1
                  ELSE 0
                END";
    }

    /**
     * SQL for the outcome key of a learner's unit in a course (see the class comment).
     *
     * @param string $ucc Alias of competency_usercompcourse
     * @return string
     */
    public static function outcome_sql(string $ucc): string {
        $rpl = self::in_list(self::get_rpl_course_ids());
        $withdrawn = self::withdrawn_sql("{$ucc}.userid", "{$ucc}.courseid");
        return "CASE
                  WHEN {$ucc}.grade IS NOT NULL AND {$ucc}.proficiency = 1 AND {$ucc}.courseid {$rpl} THEN 'rpl'
                  WHEN {$ucc}.grade IS NOT NULL AND {$ucc}.proficiency = 1 THEN 'competent'
                  WHEN {$ucc}.grade IS NOT NULL THEN 'notyet'
                  WHEN ({$withdrawn}) = 1 THEN 'withdrawn'
                  ELSE 'continuing'
                END";
    }

    /**
     * SQL for the time the learner's unit was last rated in the course (the latest rating evidence logged in the
     * course), or NULL.
     *
     * @param string $ucc Alias of competency_usercompcourse
     * @return string
     */
    public static function rated_time_sql(string $ucc): string {
        return "(SELECT MAX(re.timecreated)
                   FROM {competency_evidence} re
                   JOIN {competency_usercomp} ruc ON ruc.id = re.usercompetencyid
                   JOIN {context} rctx ON rctx.id = re.contextid
                  WHERE ruc.userid = {$ucc}.userid AND ruc.competencyid = {$ucc}.competencyid
                    AND rctx.contextlevel = " . CONTEXT_COURSE . " AND rctx.instanceid = {$ucc}.courseid
                    AND re.action = " . evidence::ACTION_OVERRIDE . " AND {$ucc}.grade IS NOT NULL)";
    }

    /**
     * SQL for the user who last rated the learner's unit in the course, or NULL.
     *
     * @param string $ucc Alias of competency_usercompcourse
     * @return string
     */
    public static function rated_by_sql(string $ucc): string {
        return "(SELECT MAX(re.actionuserid)
                   FROM {competency_evidence} re
                   JOIN {competency_usercomp} ruc ON ruc.id = re.usercompetencyid
                   JOIN {context} rctx ON rctx.id = re.contextid
                  WHERE ruc.userid = {$ucc}.userid AND ruc.competencyid = {$ucc}.competencyid
                    AND rctx.contextlevel = " . CONTEXT_COURSE . " AND rctx.instanceid = {$ucc}.courseid
                    AND re.action = " . evidence::ACTION_OVERRIDE . " AND {$ucc}.grade IS NOT NULL
                    AND re.timecreated = " . self::rated_time_sql($ucc) . ")";
    }

    /**
     * SQL for the qualification code of a unit: the ID number of the competency above it (the qualification, when the
     * framework has one at the top), else the framework's ID number.
     *
     * @param string $competencyidfield
     * @return string
     */
    public static function qualification_code_sql(string $competencyidfield): string {
        return "COALESCE(
                    (SELECT NULLIF(qp.idnumber, '') FROM {competency} qc JOIN {competency} qp ON qp.id = qc.parentid
                      WHERE qc.id = {$competencyidfield}),
                    (SELECT qf.idnumber FROM {competency} qc2 JOIN {competency_framework} qf ON qf.id = qc2.competencyframeworkid
                      WHERE qc2.id = {$competencyidfield}))";
    }

    /**
     * The code to export for an outcome: the setting, or the AVETMISS default.
     *
     * @param string $outcome
     * @return string
     */
    public static function code(string $outcome): string {
        if (!isset(self::DEFAULT_CODES[$outcome])) {
            return '';
        }
        $value = get_config('report_evidencereporter', 'smscode_' . $outcome);
        return ($value === false || $value === null) ? self::DEFAULT_CODES[$outcome] : trim((string) $value);
    }

    /**
     * The name of an outcome.
     *
     * @param string $outcome
     * @return string
     */
    public static function label(string $outcome): string {
        return in_array($outcome, self::OUTCOMES, true) ? get_string('smsoutcome_' . $outcome, 'report_evidencereporter') : '';
    }

    /**
     * Outcome names, for filters.
     *
     * @return string[]
     */
    public static function get_outcome_options(): array {
        $options = [];
        foreach (self::OUTCOMES as $outcome) {
            $options[$outcome] = self::label($outcome);
        }
        return $options;
    }

    /**
     * A date as the SMS export setting says, or '' for none.
     *
     * @param mixed $time
     * @return string
     */
    public static function date($time): string {
        if (empty($time)) {
            return '';
        }
        $setting = (string) get_config('report_evidencereporter', 'smsdateformat');
        $format = self::DATEFORMATS[$setting] ?? self::DATEFORMATS['dmy'];
        return userdate((int) $time, $format, 99, false, false);
    }

    /**
     * Examples of each date format, for the setting.
     *
     * @return string[]
     */
    public static function get_date_choices(): array {
        $example = make_timestamp(2027, 3, 5, 12, 0);
        $choices = [];
        foreach (self::DATEFORMATS as $key => $format) {
            $choices[$key] = userdate($example, $format, 99, false, false);
        }
        return $choices;
    }
}
