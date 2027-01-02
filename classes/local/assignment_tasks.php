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
 * An assignment's tasks, and the competencies each one shows, the way Question competencies maps quiz questions and
 * {@see checklist_mappings} maps checklist items. Set on a page of its own from the assignment's More menu.
 *
 * Mapping a task to a competency links the assignment to it too. If the two come apart later (the link is removed in the
 * assignment's settings, or a competency is linked there that no task shows), it's flagged. Tasks record coverage only:
 * the assignment is still marked as a whole, and mapping never rates a competency.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class assignment_tasks {
    /** @var string Tasks. */
    public const TABLE = 'report_evidencereporter_task';
    /** @var string Competencies each task shows. */
    public const MAPS = 'report_evidencereporter_tkmap';

    /** @var string Capability to map tasks: the one Moodle asks for to link competencies to activities. */
    public const CAPABILITY = 'moodle/competency:coursecompetencymanage';

    /**
     * Whether the current user may map an assignment's tasks: they can link its competencies and change its settings
     * (so an assignment locked to managers stays locked here).
     *
     * @param \context_module $context
     * @return bool
     */
    public static function can_manage(\context_module $context): bool {
        return has_all_capabilities([self::CAPABILITY, 'moodle/course:manageactivities'], $context);
    }

    /**
     * An assignment's tasks, in order.
     *
     * @param int $cmid
     * @return stdClass[] id => id, number (from 1), custom (its own heading, '' for none), heading ("Task 2", or
     *     its own, e.g. "Part B"), name, label ("Task 2: Plan together"), competencyids int[]
     */
    public static function get(int $cmid): array {
        global $DB;
        $tasks = [];
        $n = 0;
        foreach ($DB->get_records(self::TABLE, ['cmid' => $cmid], 'sortorder, id') as $row) {
            $n++;
            $name = format_string($row->name, true, ['escape' => false]);
            $custom = format_string($row->heading, true, ['escape' => false]);
            $heading = $custom !== '' ? $custom : self::number_label($n);
            $tasks[(int) $row->id] = (object) [
                'id' => (int) $row->id,
                'number' => $n,
                'custom' => $custom,
                'heading' => $heading,
                'name' => $name,
                'label' => $heading . ($name !== '' ? ': ' . $name : ''),
                'competencyids' => [],
            ];
        }
        if ($tasks) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($tasks));
            foreach ($DB->get_records_select(self::MAPS, "taskid {$insql}", $params, 'id', 'id, taskid, competencyid') as $map) {
                $tasks[(int) $map->taskid]->competencyids[] = (int) $map->competencyid;
            }
        }
        return $tasks;
    }

    /**
     * "Task 2": a task's heading when it has none of its own.
     *
     * @param int $number
     * @return string
     */
    public static function number_label(int $number): string {
        return get_string('tasknumber', 'report_evidencereporter', $number);
    }

    /**
     * A heading to suggest for the next task, carrying on from the one before: "Task 3" after "Task 2", "Part C" after
     * "Part B". "Task n" when there's nothing to carry on from.
     *
     * @param string $previous The heading before, '' for none
     * @param int $number The task's place
     * @return string
     */
    public static function next_heading(string $previous, int $number): string {
        $previous = trim($previous);
        if (preg_match('/^(.*?)(\d{1,4})$/u', $previous, $m)) {
            return $m[1] . ((int) $m[2] + 1);
        }
        if (preg_match('/^(.*\s)?([A-Ya-y])$/u', $previous, $m)) {
            return $m[1] . chr(ord($m[2]) + 1);
        }
        return self::number_label($number);
    }

    /**
     * The assignment's activity instructions, ready to show.
     *
     * @param \cm_info $cm
     * @return string HTML, '' when there are none
     */
    public static function instructions(\cm_info $cm): string {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $assign = $DB->get_record('assign', ['id' => $cm->instance], 'id, activity, activityformat', MUST_EXIST);
        if (html_is_blank((string) $assign->activity)) {
            return '';
        }
        $text = file_rewrite_pluginfile_urls(
            $assign->activity,
            'pluginfile.php',
            $cm->context->id,
            'mod_assign',
            ASSIGN_ACTIVITYATTACHMENT_FILEAREA,
            0
        );
        return format_text($text, $assign->activityformat, ['context' => $cm->context, 'overflowdiv' => true]);
    }

    /**
     * Save an assignment's tasks (replacing what it had), and link the assignment to every competency they show.
     *
     * @param int $cmid
     * @param array[] $rows In order: id (0 for a new task), heading (its own, '' or left out for "Task n"), name,
     *     competencyids. Rows with none of them are left out.
     * @return int[] Competencies newly linked to the assignment
     */
    public static function save(int $cmid, array $rows): array {
        global $DB, $USER;
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        $current = $DB->get_records(self::TABLE, ['cmid' => $cmid]);
        $kept = [];
        $order = 0;
        foreach ($rows as $row) {
            $heading = \core_text::substr(trim((string) ($row['heading'] ?? '')), 0, 50);
            $name = self::clean_name((string) $row['name'], $heading);
            $ids = array_values(array_unique(array_filter(array_map('intval', $row['competencyids']))));
            if ($heading === '' && $name === '' && !$ids) {
                continue;
            }
            $order++;
            $existing = $current[(int) $row['id']] ?? null;
            if ($existing) {
                $taskid = (int) $existing->id;
                if (
                    $existing->heading !== $heading || $existing->name !== $name
                    || (int) $existing->sortorder !== $order
                ) {
                    $DB->update_record(self::TABLE, (object) ['id' => $taskid, 'heading' => $heading, 'name' => $name,
                        'sortorder' => $order, 'usermodified' => (int) $USER->id, 'timemodified' => $now]);
                }
            } else {
                $taskid = (int) $DB->insert_record(self::TABLE, (object) ['cmid' => $cmid, 'heading' => $heading,
                    'name' => $name,
                    'sortorder' => $order, 'usermodified' => (int) $USER->id, 'timecreated' => $now, 'timemodified' => $now]);
            }
            $kept[$taskid] = true;
            self::set_competencies($taskid, $ids);
        }
        self::delete_tasks(array_keys(array_diff_key($current, $kept)));
        $linked = self::link($cmid);
        $transaction->allow_commit();
        return $linked;
    }

    /**
     * A task's name without its heading ("Task 2: Plan together" becomes "Plan together"), which is kept separately.
     *
     * @param string $name
     * @param string $heading The task's own heading, if it has one
     * @return string
     */
    public static function clean_name(string $name, string $heading = ''): string {
        $name = trim($name);
        $start = preg_quote(trim(get_string('tasknumber', 'report_evidencereporter', '')), '/') . '\s*\d+';
        if ($heading !== '') {
            $start = '(?:' . $start . '|' . preg_quote($heading, '/') . ')';
        }
        $name = (string) preg_replace('/^' . $start . '\s*(?:[:.)\x{2013}\x{2014}-]\s*|$)/iu', '', $name);
        return \core_text::substr($name, 0, 255);
    }

    /**
     * Set the competencies a task shows (replacing what it had).
     *
     * @param int $taskid
     * @param int[] $competencyids
     */
    private static function set_competencies(int $taskid, array $competencyids): void {
        global $DB, $USER;
        $current = $DB->get_records_menu(self::MAPS, ['taskid' => $taskid], '', 'competencyid, id');
        foreach ($current as $competencyid => $id) {
            if (!in_array((int) $competencyid, $competencyids, true)) {
                $DB->delete_records(self::MAPS, ['id' => $id]);
            }
        }
        foreach ($competencyids as $competencyid) {
            if (!isset($current[$competencyid])) {
                $DB->insert_record(self::MAPS, (object) ['taskid' => $taskid, 'competencyid' => $competencyid,
                    'usermodified' => (int) $USER->id, 'timecreated' => time()]);
            }
        }
    }

    /**
     * Link the assignment to the competencies its tasks show, where it isn't yet (adding them to the course's too if
     * they've been taken out). With PC matrix feedback the link is set to Do nothing on completion, as the matrix records
     * the evidence criterion by criterion; otherwise it has Moodle's default.
     *
     * @param int $cmid
     * @param int|null $only Just this competency
     * @return int[] Competencies newly linked
     */
    public static function link(int $cmid, ?int $only = null): array {
        global $DB;
        $ids = array_keys(self::checks($cmid)->notlinked);
        if ($only !== null) {
            $ids = array_values(array_intersect($ids, [$only]));
        }
        if (!$ids) {
            return [];
        }
        $cm = get_coursemodule_from_id('assign', $cmid, 0, false, MUST_EXIST);
        $pcmatrix = self::uses_pcmatrix((int) $cm->instance);
        foreach ($ids as $id) {
            if (!$DB->record_exists('competency_coursecomp', ['courseid' => $cm->course, 'competencyid' => $id])) {
                \core_competency\api::add_competency_to_course($cm->course, $id);
            }
            \core_competency\api::add_competency_to_course_module($cm, $id);
            if ($pcmatrix) {
                $link = \core_competency\course_module_competency::get_record(['cmid' => $cmid, 'competencyid' => $id]);
                $link->set('ruleoutcome', \core_competency\course_module_competency::OUTCOME_NONE);
                $link->update();
            }
        }
        return $ids;
    }

    /**
     * Is PC matrix feedback turned on for an assignment?
     *
     * @param int $assignid
     * @return bool
     */
    public static function uses_pcmatrix(int $assignid): bool {
        global $DB;
        return \core_component::get_component_directory('assignfeedback_pcmatrix') !== null
            && $DB->record_exists_select(
                'assign_plugin_config',
                "assignment = :assignment AND plugin = 'pcmatrix' AND subtype = 'assignfeedback' AND name = 'enabled' AND "
                    . $DB->sql_compare_text('value') . " = '1'",
                ['assignment' => $assignid]
            );
    }

    /**
     * What doesn't add up for an assignment with tasks: competencies a task shows that the assignment isn't linked to,
     * competencies it's linked to that no task shows, and tasks with no competencies. Nothing for one with no tasks.
     *
     * @param int $cmid
     * @return stdClass {notlinked: competencyid => string[] task headings, unmapped: competencyid[], empty: string[]
     *     task headings}
     */
    public static function checks(int $cmid): stdClass {
        global $DB;
        $result = (object) ['notlinked' => [], 'unmapped' => [], 'empty' => []];
        $tasks = self::get($cmid);
        if (!$tasks) {
            return $result;
        }
        $linked = array_map('intval', $DB->get_fieldset_select('competency_modulecomp', 'competencyid', 'cmid = ?', [$cmid]));
        $mapped = [];
        foreach ($tasks as $task) {
            if (!$task->competencyids) {
                $result->empty[] = $task->heading;
            }
            foreach ($task->competencyids as $id) {
                $mapped[$id][] = $task->heading;
            }
        }
        $exists = $mapped ? $DB->get_records_list('competency', 'id', array_keys($mapped), '', 'id') : [];
        $result->notlinked = array_diff_key(array_intersect_key($mapped, $exists), array_flip($linked));
        $result->unmapped = array_values(array_diff($linked, array_keys($mapped)));
        return $result;
    }

    /**
     * The same, as sentences for the page, the blank assessor guide's review notes and the pre-use review.
     *
     * @param int $cmid
     * @return string[] key (tasknotlinked, taskunmapped, taskempty) => sentence
     */
    public static function problems(int $cmid): array {
        $checks = self::checks($cmid);
        $list = fn($ids) => implode(', ', checklist_mappings::labels($ids));
        $problems = [];
        if ($checks->notlinked) {
            $problems['tasknotlinked'] = terms::str('tasknotlinked', $list(array_keys($checks->notlinked)));
        }
        if ($checks->unmapped) {
            $problems['taskunmapped'] = terms::str('taskunmapped', $list($checks->unmapped));
        }
        if ($checks->empty) {
            $problems['taskempty'] = terms::str('taskempty', implode(', ', $checks->empty));
        }
        return $problems;
    }

    /**
     * Competencies to choose from: the course's, at their lowest level, in framework order, plus any already mapped.
     *
     * @param int $courseid
     * @param int $cmid
     * @return string[] competencyid => label
     */
    public static function options(int $courseid, int $cmid): array {
        global $DB;
        $options = checklist_mappings::course_options($courseid);
        $mapped = array_merge([], ...array_values(array_map(fn($task) => $task->competencyids, self::get($cmid))));
        if ($options) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($options));
            $parents = $DB->get_fieldset_sql("SELECT DISTINCT parentid FROM {competency} WHERE parentid {$insql}", $params);
            $options = array_diff_key($options, array_diff_key(array_flip($parents), array_flip($mapped)));
        }
        return $options + checklist_mappings::labels(array_diff($mapped, array_keys($options)));
    }

    /**
     * Mapped tasks in a course, for the mapping matrix and the Mapping tracker: "Task 2" (or its own heading) by assignment and
     * competency.
     *
     * @param int $courseid
     * @param int[] $competencyids
     * @return array cmid => competencyid => string[]
     */
    public static function for_matrix(int $courseid, array $competencyids): array {
        global $DB;
        if (!$competencyids) {
            return [];
        }
        $wanted = array_flip($competencyids);
        $cmids = $DB->get_fieldset_sql(
            "SELECT DISTINCT t.cmid
               FROM {" . self::TABLE . "} t
               JOIN {course_modules} cm ON cm.id = t.cmid AND cm.deletioninprogress = 0
              WHERE cm.course = ?",
            [$courseid]
        );
        $result = [];
        foreach ($cmids as $cmid) {
            foreach (self::get((int) $cmid) as $task) {
                foreach ($task->competencyids as $id) {
                    if (isset($wanted[$id])) {
                        $result[(int) $cmid][$id][] = $task->heading;
                    }
                }
            }
        }
        return $result;
    }

    /**
     * Mappings in an assignment (each task and competency counts once).
     *
     * @param int $cmid
     * @return int
     */
    public static function count(int $cmid): int {
        return array_sum(array_map(fn($task) => count($task->competencyids), self::get($cmid)));
    }

    /**
     * Delete tasks and their mappings.
     *
     * @param int[] $taskids
     */
    private static function delete_tasks(array $taskids): void {
        global $DB;
        if ($taskids) {
            $DB->delete_records_list(self::MAPS, 'taskid', $taskids);
            $DB->delete_records_list(self::TABLE, 'id', $taskids);
        }
    }

    /**
     * Remove an assignment's tasks (when the activity is deleted).
     *
     * @param int $cmid
     */
    public static function delete_for_activity(int $cmid): void {
        global $DB;
        self::delete_tasks($DB->get_fieldset_select(self::TABLE, 'id', 'cmid = ?', [$cmid]));
    }
}
