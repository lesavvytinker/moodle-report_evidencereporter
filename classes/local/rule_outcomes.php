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

use core_competency\course_competency;
use stdClass;

/**
 * Course and activity competency rules ("Upon course completion" / "Upon activity completion").
 *
 * Moodle sets every new link to Attach evidence, with no setting to change it. In a suite where the assessor makes
 * every judgement, that only adds "course completed" and "activity completed" notes to each learner's evidence. This
 * sets existing links to Do nothing for a course or a whole category, and (by the site setting) sets new links to Do
 * nothing a few minutes after they're made.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rule_outcomes {
    /** @var string Setting: leave new links as Moodle makes them. */
    public const NEW_OFF = 'off';
    /** @var string Setting: new course links to Do nothing. */
    public const NEW_COURSE = 'course';
    /** @var string Setting: new course and activity links to Do nothing. */
    public const NEW_ALL = 'all';

    /** @var string Capability Moodle requires to change these rules. */
    public const CAPABILITY = 'moodle/competency:coursecompetencyconfigure';

    /** @var string[] The tables, by kind of link. */
    private const TABLES = ['course' => 'competency_coursecomp', 'activity' => 'competency_modulecomp'];

    /**
     * Choices for the site setting.
     *
     * @return array
     */
    public static function setting_choices(): array {
        return [
            self::NEW_COURSE => get_string('rules_new_course', 'report_evidencereporter'),
            self::NEW_ALL => get_string('rules_new_all', 'report_evidencereporter'),
            self::NEW_OFF => get_string('rules_new_off', 'report_evidencereporter'),
        ];
    }

    /**
     * The outcomes and their names, in Moodle's order.
     *
     * @return array outcome => name
     */
    public static function outcome_names(): array {
        return course_competency::get_ruleoutcome_list();
    }

    /**
     * The courses a course or category page covers that the user can change the rules in.
     *
     * @param \context $context Course or category
     * @return int[] Course ids
     */
    public static function courses(\context $context): array {
        if ($context instanceof \context_course) {
            return has_capability(self::CAPABILITY, $context) ? [(int) $context->instanceid] : [];
        }
        if (!$context instanceof \context_coursecat) {
            return [];
        }
        $ids = [];
        $category = \core_course_category::get($context->instanceid, MUST_EXIST, true);
        foreach ($category->get_courses(['recursive' => true]) as $course) {
            if (has_capability(self::CAPABILITY, \context_course::instance($course->id))) {
                $ids[] = (int) $course->id;
            }
        }
        return $ids;
    }

    /**
     * Can the user use the page for this course or category?
     *
     * @param \context $context
     * @return bool
     */
    public static function can_manage(\context $context): bool {
        return \core_competency\api::is_enabled() && has_capability(self::CAPABILITY, $context);
    }

    /**
     * How many links have each outcome.
     *
     * @param int[] $courseids
     * @return array kind (course, activity) => [outcome => count]
     */
    public static function counts(array $courseids): array {
        global $DB;
        $result = [];
        foreach (array_keys(self::TABLES) as $kind) {
            $result[$kind] = array_fill_keys(array_keys(self::outcome_names()), 0);
        }
        if (!$courseids) {
            return $result;
        }
        [$in, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql("SELECT ruleoutcome, COUNT(1) AS n
                                        FROM {competency_coursecomp}
                                       WHERE courseid $in
                                    GROUP BY ruleoutcome", $params);
        foreach ($rows as $row) {
            $result['course'][(int) $row->ruleoutcome] = (int) $row->n;
        }
        $rows = $DB->get_records_sql("SELECT mc.ruleoutcome, COUNT(1) AS n
                                        FROM {competency_modulecomp} mc
                                        JOIN {course_modules} cm ON cm.id = mc.cmid
                                       WHERE cm.course $in
                                    GROUP BY mc.ruleoutcome", $params);
        foreach ($rows as $row) {
            $result['activity'][(int) $row->ruleoutcome] = (int) $row->n;
        }
        return $result;
    }

    /**
     * Set every link in the courses to Do nothing.
     *
     * @param int[] $courseids Courses the user may change (see courses())
     * @param bool $activities Activity links too
     * @return stdClass course, activity: number changed
     */
    public static function set_none(array $courseids, bool $activities): stdClass {
        global $DB, $USER;
        $result = (object) ['course' => 0, 'activity' => 0];
        if (!$courseids) {
            return $result;
        }
        $now = time();
        foreach (array_chunk($courseids, 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $params['none'] = course_competency::OUTCOME_NONE;
            $set = ['setnone' => course_competency::OUTCOME_NONE, 'now' => $now, 'user' => $USER->id];
            $where = "courseid $in AND ruleoutcome <> :none";
            $result->course += $DB->count_records_select('competency_coursecomp', $where, $params);
            $DB->execute("UPDATE {competency_coursecomp}
                             SET ruleoutcome = :setnone, timemodified = :now, usermodified = :user
                           WHERE $where", $params + $set);
            if ($activities) {
                $where = "ruleoutcome <> :none AND cmid IN (SELECT id FROM {course_modules} WHERE course $in)";
                $result->activity += $DB->count_records_select('competency_modulecomp', $where, $params);
                $DB->execute("UPDATE {competency_modulecomp}
                                 SET ruleoutcome = :setnone, timemodified = :now, usermodified = :user
                               WHERE $where", $params + $set);
            }
        }
        return $result;
    }

    /**
     * Set links made since the setting was turned on, and not changed since, to Do nothing. Run by the task.
     *
     * A link someone has set to Attach evidence (or anything else) on purpose has been changed since it was made, so
     * it's left alone (changed more than 5 seconds after it was made; Moodle's own saves when adding take less).
     *
     * @return stdClass course, activity: number changed
     */
    public static function apply_new(): stdClass {
        global $DB;
        $result = (object) ['course' => 0, 'activity' => 0];
        $setting = get_config('report_evidencereporter', 'newrules') ?: self::NEW_COURSE;
        if ($setting === self::NEW_OFF) {
            return $result;
        }
        $kinds = $setting === self::NEW_ALL ? ['course', 'activity'] : ['course'];
        $params = ['evidence' => course_competency::OUTCOME_EVIDENCE,
            'since' => (int) get_config('report_evidencereporter', 'newrulesfrom')];
        $set = ['none' => course_competency::OUTCOME_NONE, 'now' => time()];
        $where = "ruleoutcome = :evidence AND timecreated >= :since AND timemodified <= timecreated + 5";
        foreach ($kinds as $kind) {
            $table = self::TABLES[$kind];
            $result->$kind = $DB->count_records_select($table, $where, $params);
            if ($result->$kind) {
                $DB->execute("UPDATE {" . $table . "} SET ruleoutcome = :none, timemodified = :now WHERE $where", $params + $set);
            }
        }
        return $result;
    }

    /**
     * The setting changed: new links are counted from now.
     */
    public static function setting_changed(): void {
        set_config('newrulesfrom', time(), 'report_evidencereporter');
    }
}
