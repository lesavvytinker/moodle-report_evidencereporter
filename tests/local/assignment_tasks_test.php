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

use core_competency\course_module_competency;
use report_evidencereporter\form\task_map_form;

#[\PHPUnit\Framework\Attributes\CoversClass(assignment_tasks::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(task_map_form::class)]
/**
 * Tests for an assignment's tasks mapped to competencies.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\assignment_tasks
 * @covers     \report_evidencereporter\form\task_map_form
 */
final class assignment_tasks_test extends \advanced_testcase {
    /**
     * A unit with three criteria in a course, and an assignment linked to the first.
     *
     * @return \stdClass
     */
    private function setup_data(): \stdClass {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $d = new \stdClass();
        $fw = $cgen->create_framework(['shortname' => 'CHC', 'idnumber' => 'CHC-FW']);
        $d->unit = (int) $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'CHCCDE027',
            'shortname' => 'CHCCDE027 Community development'])->get('id');
        $d->pc = [];
        foreach (['1.1', '1.2', '1.3'] as $n) {
            $d->pc[$n] = (int) $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'parentid' => $d->unit,
                'idnumber' => 'PC' . $n, 'shortname' => 'Criterion ' . $n, 'description' => ''])->get('id');
        }
        $d->course = $gen->create_course();
        foreach (array_merge([$d->unit], $d->pc) as $id) {
            $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $id]);
        }
        $d->assign = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Project plan']);
        $d->cmid = (int) $d->assign->cmid;
        $cgen->create_course_module_competency(['competencyid' => $d->pc['1.1'], 'cmid' => $d->cmid]);
        return $d;
    }

    /**
     * Competencies an assignment is linked to.
     *
     * @param int $cmid
     * @return int[]
     */
    private function linked(int $cmid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select('competency_modulecomp', 'competencyid', 'cmid = ?', [$cmid]));
    }

    /**
     * Saving tasks numbers them in order, cleans their names, and links the assignment to what they show. Saving again
     * keeps the ones still there, and taking a competency off every task leaves the assignment linked.
     */
    public function test_save_and_link(): void {
        $d = $this->setup_data();
        $this->assertSame([], assignment_tasks::problems($d->cmid), 'No tasks: nothing to flag.');
        $linked = assignment_tasks::save($d->cmid, [
            ['id' => 0, 'name' => 'Task 1: Listen', 'competencyids' => [$d->pc['1.1'], $d->pc['1.2']]],
            ['id' => 0, 'name' => '', 'competencyids' => []],
            ['id' => 0, 'name' => 'Plan together', 'competencyids' => [$d->pc['1.2'], $d->pc['1.3']]],
        ]);
        $this->assertEqualsCanonicalizing([$d->pc['1.2'], $d->pc['1.3']], $linked);
        $this->assertEqualsCanonicalizing(array_values($d->pc), $this->linked($d->cmid));
        $tasks = array_values(assignment_tasks::get($d->cmid));
        $this->assertSame(['Task 1: Listen', 'Task 2: Plan together'], array_column($tasks, 'label'));
        $this->assertSame([], assignment_tasks::problems($d->cmid));
        $this->assertSame(4, assignment_tasks::count($d->cmid));

        $linked = assignment_tasks::save($d->cmid, [
            ['id' => $tasks[1]->id, 'name' => 'Plan together', 'competencyids' => [$d->pc['1.3']]],
            ['id' => 0, 'name' => 'Review', 'competencyids' => []],
        ]);
        $this->assertSame([], $linked);
        $now = array_values(assignment_tasks::get($d->cmid));
        $this->assertSame($tasks[1]->id, $now[0]->id);
        $this->assertSame(['Task 1: Plan together', 'Task 2: Review'], array_column($now, 'label'));
        $this->assertCount(3, $this->linked($d->cmid));
        $checks = assignment_tasks::checks($d->cmid);
        $this->assertEqualsCanonicalizing([$d->pc['1.1'], $d->pc['1.2']], $checks->unmapped);
        $this->assertSame(['Task 2'], $checks->empty);
        $this->assertSame(['taskunmapped', 'taskempty'], array_keys(assignment_tasks::problems($d->cmid)));
    }

    /**
     * A link removed in the assignment's settings is flagged, in the matrix too, and can be put back, even when the
     * competency has been taken out of the course.
     */
    public function test_not_linked(): void {
        global $DB;
        $d = $this->setup_data();
        assignment_tasks::save($d->cmid, [
            ['id' => 0, 'name' => 'Listen', 'competencyids' => [$d->pc['1.1'], $d->pc['1.2']]],
        ]);
        \core_competency\api::remove_competency_from_course_module($d->cmid, $d->pc['1.2']);
        \core_competency\api::add_competency_to_course_module($d->cmid, $d->pc['1.3']);
        $this->assertSame([$d->pc['1.2'] => ['Task 1']], assignment_tasks::checks($d->cmid)->notlinked);
        $this->assertStringContainsString('PC1.2', assignment_tasks::problems($d->cmid)['tasknotlinked']);

        $matrix = mapping_matrix::build((int) $d->course->id, $d->unit);
        $text = [];
        foreach ($matrix->rows as $row) {
            $text[$row->idnumber] = mapping_matrix::cell_text($row, $d->cmid);
        }
        $this->assertSame(
            ['CHCCDE027' => '', 'PC1.1' => 'Task 1', 'PC1.2' => 'Task 1 (not linked)', 'PC1.3' => '✓ (no task)'],
            $text
        );
        $this->assertSame(['Task 1: Listen'], $matrix->tasks[0]->parts);
        $this->assertStringContainsString('Task 1: Listen', mapping_matrix::html($matrix));

        \core_competency\api::remove_competency_from_course($d->course->id, $d->pc['1.2']);
        $this->assertArrayHasKey($d->pc['1.2'], assignment_tasks::options((int) $d->course->id, $d->cmid));
        $this->assertSame([], assignment_tasks::link($d->cmid, $d->pc['1.1']));
        $this->assertSame([$d->pc['1.2']], assignment_tasks::link($d->cmid, $d->pc['1.2']));
        $this->assertTrue($DB->record_exists('competency_coursecomp', ['courseid' => $d->course->id,
            'competencyid' => $d->pc['1.2']]));
        $this->assertSame([], assignment_tasks::checks($d->cmid)->notlinked);
    }

    /**
     * Links made from tasks have Moodle's default outcome (attach evidence), or Do nothing where PC matrix records the
     * evidence itself. Only the lowest-level competencies are offered.
     */
    public function test_outcome_and_options(): void {
        global $DB;
        $d = $this->setup_data();
        $this->assertSame(array_values($d->pc), array_keys(assignment_tasks::options((int) $d->course->id, $d->cmid)));
        assignment_tasks::save($d->cmid, [['id' => 0, 'name' => 'A', 'competencyids' => [$d->pc['1.2']]]]);
        $outcome = fn($id) => (int) $DB->get_field('competency_modulecomp', 'ruleoutcome', ['cmid' => $d->cmid,
            'competencyid' => $id]);
        $this->assertSame(course_module_competency::OUTCOME_EVIDENCE, $outcome($d->pc['1.2']));
        if (\core_component::get_component_directory('assignfeedback_pcmatrix') === null) {
            $this->assertFalse(assignment_tasks::uses_pcmatrix((int) $d->assign->id));
            return;
        }
        $DB->delete_records('assign_plugin_config', ['assignment' => $d->assign->id, 'plugin' => 'pcmatrix']);
        $DB->insert_record('assign_plugin_config', ['assignment' => $d->assign->id, 'plugin' => 'pcmatrix',
            'subtype' => 'assignfeedback', 'name' => 'enabled', 'value' => '1']);
        assignment_tasks::save($d->cmid, [['id' => 0, 'name' => 'A', 'competencyids' => [$d->pc['1.3']]]]);
        $this->assertSame(course_module_competency::OUTCOME_NONE, $outcome($d->pc['1.3']));
    }

    /**
     * Names lose a number of their own; other names are left alone.
     */
    public function test_clean_name(): void {
        foreach (
            ['Task 2: Plan' => 'Plan', 'task 3 - Review' => 'Review', 'Task 4' => '', ' Listen ' => 'Listen',
            'Task 2 people' => 'Task 2 people', 'Tasks: overview' => 'Tasks: overview'] as $name => $expected
        ) {
            $this->assertSame($expected, assignment_tasks::clean_name($name));
        }
        $this->assertSame('Listen', assignment_tasks::clean_name('Part A: Listen', 'Part A'));
    }

    /**
     * Tasks can have their own headings, shown wherever the task is; the rest stay numbered by place. New ones carry on
     * from the one before.
     */
    public function test_headings(): void {
        $d = $this->setup_data();
        assignment_tasks::save($d->cmid, [
            ['id' => 0, 'heading' => 'Part A', 'name' => 'Part A: Listen', 'competencyids' => [$d->pc['1.1']]],
            ['id' => 0, 'heading' => '', 'name' => 'Plan', 'competencyids' => [$d->pc['1.1'], $d->pc['1.2']]],
        ]);
        $this->assertSame(['Part A: Listen', 'Task 2: Plan'], array_column(array_values(assignment_tasks::get($d->cmid)), 'label'));
        $matrix = assignment_tasks::for_matrix((int) $d->course->id, [$d->pc['1.1']]);
        $this->assertSame(['Part A', 'Task 2'], $matrix[$d->cmid][$d->pc['1.1']]);

        foreach (
            [['', 1, 'Task 1'], ['Task 1', 2, 'Task 2'], ['Part A', 2, 'Part B'], ['Question 9', 2, 'Question 10'],
            ['B', 3, 'C'], ['Reflection', 3, 'Task 3']] as [$previous, $number, $expected]
        ) {
            $this->assertSame($expected, assignment_tasks::next_heading($previous, $number));
        }
        $rows = task_map_form::rows((object) ['taskheading' => ['Part A', 'Task 2', 'Task 5'], 'taskname' => ['a', 'b', 'c']]);
        $this->assertSame(['Part A', '', 'Task 5'], array_column($rows, 'heading'));
    }

    /**
     * The activity instructions are shown when there are some.
     */
    public function test_instructions(): void {
        global $DB;
        $d = $this->setup_data();
        $cm = get_fast_modinfo($d->course)->get_cm($d->cmid);
        $DB->set_field('assign', 'activity', '<p> </p>', ['id' => $d->assign->id]);
        $this->assertSame('', assignment_tasks::instructions($cm));
        $DB->set_field('assign', 'activity', '<p>Task 1: Listen</p>', ['id' => $d->assign->id]);
        $this->assertStringContainsString('Task 1: Listen', assignment_tasks::instructions($cm));
    }

    /**
     * The form's rows come back in the order chosen, with removed tasks left out.
     */
    public function test_form_order(): void {
        $names = fn($places, $names) => array_column(task_map_form::rows((object) ['taskname' => $names,
            'taskplace' => $places]), 'name');
        $this->assertSame(['A', 'B', 'C'], $names([1, 2, 3], ['A', 'B', 'C']));
        $this->assertSame(['C', 'A', 'B'], $names([1, 2, 1], ['A', 'B', 'C']));
        $this->assertSame(['B', 'C', 'A'], $names([3, 2, 3], ['A', 'B', 'C']));
        $this->assertSame(['A', 'C'], $names([0 => 1, 2 => 3], [0 => 'A', 2 => 'C']));
    }

    /**
     * The blank assessor guide lists the tasks and what they show, and notes what doesn't add up; the pre-use review
     * sees the same. Mapping tasks after a review flags the tool as changed, including reviews made before tasks existed.
     */
    public function test_guide_and_review(): void {
        $d = $this->setup_data();
        $cm = get_fast_modinfo($d->course)->get_cm($d->cmid);
        $before = tool_fingerprint::parts($cm);
        $old = array_diff_key($before, ['tasks' => 1]);
        $this->assertSame([], tool_fingerprint::changed($cm, $before));
        $this->assertSame([], tool_fingerprint::changed($cm, $old));
        $this->assertArrayNotHasKey('tasks', tool_review::facts($cm));

        assignment_tasks::save($d->cmid, [
            ['id' => 0, 'name' => 'Listen', 'competencyids' => [$d->pc['1.1']]],
            ['id' => 0, 'name' => 'Review', 'competencyids' => []],
        ]);
        $this->assertSame(['tasks'], tool_fingerprint::changed($cm, $before));
        $this->assertSame(['tasks'], tool_fingerprint::changed($cm, $old));
        $guide = new assessment_tool($cm);
        $html = $guide->build_html();
        $this->assertStringContainsString('Task 1: Listen', $html);
        $this->assertStringContainsString('Task 1</small>', $html);
        $this->assertContains('Tasks with no competencies: Task 2.', $guide->get_review_notes());
        $facts = tool_review::facts($cm);
        $this->assertFalse($facts['tasks']['ok']);
        $this->assertStringContainsString('PC1.1', $facts['tasks']['items'][0]);
    }

    /**
     * An assignment locked against changes is locked here too, and deleting one removes its tasks.
     */
    public function test_access_and_delete(): void {
        global $DB;
        $d = $this->setup_data();
        $teacher = $this->getDataGenerator()->create_and_enrol($d->course, 'editingteacher');
        $assessor = $this->getDataGenerator()->create_and_enrol($d->course, 'teacher');
        $context = \context_module::instance($d->cmid);
        assignment_tasks::save($d->cmid, [['id' => 0, 'name' => 'A', 'competencyids' => [$d->pc['1.2']]]]);
        $this->setUser($assessor);
        $this->assertFalse(assignment_tasks::can_manage($context));
        $this->setUser($teacher);
        $this->assertTrue(assignment_tasks::can_manage($context));
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $roleid, $context->id);
        $this->assertFalse(assignment_tasks::can_manage($context));

        $this->setAdminUser();
        course_delete_module($d->cmid);
        $this->assertSame(0, $DB->count_records(assignment_tasks::TABLE));
        $this->assertSame(0, $DB->count_records(assignment_tasks::MAPS));
    }
}
