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
 * How the outcome is exported depends on the reporting standard (setting): AVETMISS 8 outcome codes, the VET Information
 * Standard (a student status, status reason, subject assessment type and student activity date), or the site's own codes.
 * With the VET Information Standard, an optional transition date keeps results dated before it on AVETMISS codes, for the
 * final AVETMISS submission.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sms_export {
    /** @var string[] Outcome keys, in the order they are worked out. */
    public const OUTCOMES = ['credit', 'rpl', 'rplnotgranted', 'competent', 'notyet', 'withdrawn', 'continuing'];

    /** @var string[] Outcomes that are a result (the unit is rated). */
    public const RATED = ['credit', 'rpl', 'rplnotgranted', 'competent', 'notyet'];

    /** @var string[] Default codes (AVETMISS outcome identifiers). */
    public const DEFAULT_CODES = [
        'credit' => '60',
        'rpl' => '51',
        'rplnotgranted' => '52',
        'competent' => '20',
        'notyet' => '30',
        'withdrawn' => '40',
        'continuing' => '70',
    ];

    /** @var string AVETMISS 8 outcome codes. */
    public const STANDARD_AVETMISS = 'avetmiss';
    /** @var string VET Information Standard: student status, status reason, assessment type, activity date. */
    public const STANDARD_VETIS = 'vetis';
    /** @var string The site's own codes. */
    public const STANDARD_CUSTOM = 'custom';
    /** @var string[] Reporting standards, in menu order. */
    public const STANDARDS = [self::STANDARD_AVETMISS, self::STANDARD_VETIS, self::STANDARD_CUSTOM];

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
        $credit = credit_transfer::exists_sql("{$ucc}.userid", "{$ucc}.competencyid");
        return "CASE
                  WHEN {$ucc}.grade IS NOT NULL AND {$ucc}.proficiency = 1 AND {$credit} THEN 'credit'
                  WHEN {$ucc}.grade IS NOT NULL AND {$ucc}.proficiency = 1 AND {$ucc}.courseid {$rpl} THEN 'rpl'
                  WHEN {$ucc}.grade IS NOT NULL AND {$ucc}.courseid {$rpl} THEN 'rplnotgranted'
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
     * Whether SMS export applies: the Australian VET profile is the site's, or set for any framework.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        if (terms::get_site_profile() === terms::AU_VET) {
            return true;
        }
        return in_array(terms::AU_VET, terms::get_framework_profiles(), true);
    }

    /**
     * The reporting standard set for the site.
     *
     * @return string
     */
    public static function get_standard(): string {
        $standard = (string) get_config('report_evidencereporter', 'reportingstandard');
        return in_array($standard, self::STANDARDS, true) ? $standard : self::STANDARD_AVETMISS;
    }

    /**
     * The VET Information Standard transition date (start of that day), or 0 for none.
     *
     * @return int
     */
    public static function get_transition_time(): int {
        $value = trim((string) get_config('report_evidencereporter', 'vetisfrom'));
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return 0;
        }
        return make_timestamp((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0);
    }

    /**
     * The standard to export a result dated $time under: the site's, except that with the VET Information Standard and a
     * transition date, results dated before it stay on AVETMISS.
     *
     * @param int $time The result's date (0 when not rated yet)
     * @return string
     */
    public static function standard_for(int $time): string {
        $standard = self::get_standard();
        if ($standard === self::STANDARD_VETIS && $time > 0 && $time < self::get_transition_time()) {
            return self::STANDARD_AVETMISS;
        }
        return $standard;
    }

    /**
     * The code to export for an outcome under a standard: AVETMISS's outcome identifier, the VET Information Standard's
     * student status reason, or the site's own code.
     *
     * @param string $outcome
     * @param string|null $standard Null for the site's
     * @param bool $commenced For the VET Information Standard: whether the learner had commenced
     * @return string
     */
    public static function code(string $outcome, ?string $standard = null, bool $commenced = true): string {
        if (!isset(self::DEFAULT_CODES[$outcome])) {
            return '';
        }
        $standard ??= self::get_standard();
        if ($standard === self::STANDARD_VETIS) {
            return self::vetis_reason($outcome, $commenced);
        }
        if ($standard === self::STANDARD_CUSTOM) {
            $value = get_config('report_evidencereporter', 'smscode_' . $outcome);
            return ($value === false || $value === null) ? self::DEFAULT_CODES[$outcome] : trim((string) $value);
        }
        return self::DEFAULT_CODES[$outcome];
    }

    /**
     * VET Information Standard student status for a subject (unit) enrolment.
     *
     * Rated, or withdrawn after commencing: Concluded. Withdrawn before commencing: Cancelled. Not rated: Commenced once
     * the learner has started, otherwise Registered.
     *
     * @param string $outcome
     * @param bool $commenced
     * @return string
     */
    public static function vetis_status(string $outcome, bool $commenced): string {
        switch ($outcome) {
            case 'credit':
            case 'rpl':
            case 'rplnotgranted':
            case 'competent':
            case 'notyet':
                $status = 'concluded';
                break;
            case 'withdrawn':
                $status = $commenced ? 'concluded' : 'cancelled';
                break;
            case 'continuing':
                $status = $commenced ? 'commenced' : 'registered';
                break;
            default:
                return '';
        }
        return get_string('vetisstatus_' . $status, 'report_evidencereporter');
    }

    /**
     * VET Information Standard student status reason for a subject (unit) enrolment.
     *
     * @param string $outcome
     * @param bool $commenced
     * @return string
     */
    public static function vetis_reason(string $outcome, bool $commenced): string {
        $map = [
            'credit' => 'credittransfer',
            'rpl' => 'successful',
            'rplnotgranted' => 'unsuccessful',
            'competent' => 'successful',
            'notyet' => 'unsuccessful',
            'withdrawn' => $commenced ? 'formalwithdrawal' : 'notapplicable',
            'continuing' => 'notapplicable',
        ];
        return isset($map[$outcome]) ? get_string('vetisreason_' . $map[$outcome], 'report_evidencereporter') : '';
    }

    /**
     * VET Information Standard subject assessment type: Not applicable for a credit transfer, Recognition of prior
     * learning in an RPL course, else Standard.
     *
     * @param bool $isrpl
     * @param string $outcome Outcome or status reason, when known
     * @return string
     */
    public static function vetis_assessment_type(bool $isrpl, string $outcome = ''): string {
        if ($outcome === 'credit' || $outcome === 'credittransfer') {
            return get_string('vetisassessment_notapplicable', 'report_evidencereporter');
        }
        return get_string($isrpl ? 'vetisassessment_rpl' : 'vetisassessment_standard', 'report_evidencereporter');
    }

    /**
     * The student activity date: when the learner entered their current status. Concluded: the result date (or, for a
     * withdrawal, when the enrolment was suspended). Cancelled: when it was suspended. Commenced: the enrolment's start.
     * Registered: when they were enrolled.
     *
     * @param stdClass $row outcome, commenced, rated, enrolstart, enrolcreated, suspended
     * @return int
     */
    public static function activity_time(stdClass $row): int {
        switch ((string) ($row->outcome ?? '')) {
            case 'credit':
            case 'rpl':
            case 'rplnotgranted':
            case 'competent':
            case 'notyet':
                return (int) $row->rated;
            case 'withdrawn':
                return (int) $row->suspended;
            case 'continuing':
                return !empty($row->commenced) ? (int) $row->enrolstart : (int) $row->enrolcreated;
        }
        return 0;
    }

    /**
     * SQL that is 1 once the learner has started the unit in the course: it's rated, or they've been into the course.
     *
     * @param string $ucc Alias of competency_usercompcourse
     * @return string
     */
    public static function commenced_sql(string $ucc): string {
        return "CASE WHEN {$ucc}.grade IS NOT NULL OR EXISTS (SELECT 1 FROM {user_lastaccess} cla
                                                               WHERE cla.userid = {$ucc}.userid
                                                                 AND cla.courseid = {$ucc}.courseid)
                     THEN 1 ELSE 0 END";
    }

    /**
     * SQL for the learner's enrolment in the course: its start (or when it was made, if it has no start date), when it
     * was made, or when it was suspended.
     *
     * @param string $ucc Alias of competency_usercompcourse
     * @param string $what 'start', 'created' or 'suspended'
     * @return string
     */
    public static function enrolment_time_sql(string $ucc, string $what): string {
        $from = "FROM {user_enrolments} tue JOIN {enrol} te ON te.id = tue.enrolid
                WHERE tue.userid = {$ucc}.userid AND te.courseid = {$ucc}.courseid";
        switch ($what) {
            case 'start':
                return "(SELECT MIN(CASE WHEN tue.timestart > 0 THEN tue.timestart ELSE tue.timecreated END) {$from})";
            case 'created':
                return "(SELECT MIN(tue.timecreated) {$from})";
            default:
                $suspended = ENROL_USER_SUSPENDED;
                return "COALESCE((SELECT MAX(tue.timemodified) {$from} AND tue.status = {$suspended}),
                                 (SELECT su.timemodified FROM {user} su WHERE su.id = {$ucc}.userid AND su.suspended = 1))";
        }
    }

    /**
     * Reporting standards, for the setting.
     *
     * @return string[]
     */
    public static function get_standard_options(): array {
        $options = [];
        foreach (self::STANDARDS as $standard) {
            $options[$standard] = get_string('reportingstandard_' . $standard, 'report_evidencereporter');
        }
        return $options;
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
