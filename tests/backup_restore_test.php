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

declare(strict_types=1);

namespace report_evidencereporter;

use report_evidencereporter\local\assignment_tasks;
use report_evidencereporter\local\checklist_mappings;
use report_evidencereporter\local\feedback_surveys;
use report_evidencereporter\local\rollover;
use report_evidencereporter\local\tool_details;
use report_evidencereporter\local\tool_fingerprint;
use report_evidencereporter\local\validation;

#[\PHPUnit\Framework\Attributes\CoversClass(\backup_report_evidencereporter_plugin::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_report_evidencereporter_plugin::class)]
/**
 * Backup and restore of Evidence Reporter's activity settings.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_report_evidencereporter_plugin
 * @covers     \restore_report_evidencereporter_plugin
 */
final class backup_restore_test extends \advanced_testcase {
    /**
     * Back up a course and restore it as a new course.
     *
     * @param \stdClass $course
     * @return int The new course's id
     */
    private function backup_and_restore(\stdClass $course): int {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        $newcourseid = \restore_dbops::create_new_course(
            $course->fullname . ' (copy)',
            $course->shortname . '_copy',
            $course->category
        );
        $rc = new \restore_controller(
            $backupid,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();
        return (int) $newcourseid;
    }

    /**
     * Tool details and a survey's assessment come across with the activities, pointing at the restored copies.
     */
    public function test_settings_restored(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => 'AT1 Report']);
        $survey = $gen->create_module('feedback', ['course' => $course->id, 'name' => 'AT1 feedback']);
        tool_details::save((int) $assign->cmid, (object) ['toolversion' => 'v3.1', 'reviewdate' => 1795000000,
            'reviewedby' => 'Bobby Doona', 'conditions' => 'Simulated workplace', 'individual' => 'Two questions each']);
        feedback_surveys::save_from_form((object) ['coursemodule' => $survey->cmid, 'modulename' => 'feedback',
            feedback_surveys::FIELD => $assign->cmid]);

        $newcourseid = $this->backup_and_restore($course);
        $modinfo = get_fast_modinfo($newcourseid);
        $newassign = array_values($modinfo->get_instances_of('assign'))[0];
        $newsurvey = array_values($modinfo->get_instances_of('feedback'))[0];
        $this->assertNotEquals($assign->cmid, $newassign->id);

        $tool = tool_details::get((int) $newassign->id);
        $this->assertSame('v3.1', $tool->toolversion);
        $this->assertEquals(1795000000, $tool->reviewdate);
        $this->assertSame('Bobby Doona', $tool->reviewedby);
        $this->assertSame('Simulated workplace', $tool->conditions);
        $this->assertSame('Two questions each', $tool->individual);
        $this->assertSame([], tool_details::get_missing_fields((int) $newassign->id));
        $this->assertSame([(int) $newsurvey->id => (int) $newassign->id], feedback_surveys::get_links($newcourseid));
        // The original keeps its own.
        $this->assertSame([(int) $survey->cmid => (int) $assign->cmid], feedback_surveys::get_links((int) $course->id));
        $this->assertSame(2, $DB->count_records(tool_details::TABLE));
    }

    /**
     * Duplicating in the same course: an assessment brings its tool details; a survey keeps its assessment.
     */
    public function test_duplicate(): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $assign = $gen->create_module('assign', ['course' => $course->id]);
        $survey = $gen->create_module('feedback', ['course' => $course->id]);
        tool_details::save((int) $assign->cmid, (object) ['toolversion' => 'v2', 'reviewdate' => 1795000000,
            'reviewedby' => 'Bobby Doona']);
        feedback_surveys::save_from_form((object) ['coursemodule' => $survey->cmid, 'modulename' => 'feedback',
            feedback_surveys::FIELD => $assign->cmid]);
        $modinfo = get_fast_modinfo($course);
        $copy = duplicate_module($course, $modinfo->get_cm($assign->cmid));
        $this->assertSame('v2', tool_details::get((int) $copy->id)->toolversion);
        $surveycopy = duplicate_module($course, get_fast_modinfo($course)->get_cm($survey->cmid));
        $this->assertSame((int) $assign->cmid, feedback_surveys::get_links((int) $course->id)[$surveycopy->id]);
    }

    /**
     * A course with a unit (one criterion) and an assessment linked to it, version 1.0, with a finalised pre-use review.
     *
     * @return \stdClass course, assign, criterion, reviewid
     */
    private function reviewed_course(): \stdClass {
        global $DB;
        set_config('enabled', 1, 'core_competency');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $d = new \stdClass();
        $d->course = $gen->create_course(['shortname' => 'CHCCCS007 T1 2027']);
        $fw = $cgen->create_framework();
        $unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'CHCCCS007']);
        $d->criterion = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'parentid' => $unit->get('id')]);
        $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $d->criterion->get('id')]);
        $d->assign = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Task A', 'grade' => 100,
            'intro' => 'Answer every question.']);
        $cgen->create_course_module_competency(['cmid' => $d->assign->cmid, 'competencyid' => $d->criterion->get('id')]);
        tool_details::save((int) $d->assign->cmid, (object) ['toolversion' => '1.0', 'reviewdate' => time(),
            'reviewedby' => 'Colin Builder']);
        $cm = get_fast_modinfo($d->course)->get_cm($d->assign->cmid);
        $d->reviewid = validation::create_preuse('Pre-use review: Task A 1.0', (int) $d->assign->cmid);
        $DB->update_record(validation::TABLE, (object) ['id' => $d->reviewid, 'status' => validation::FINAL,
            'timefinalised' => time() - DAYSECS, 'toolhashes' => json_encode(tool_fingerprint::parts($cm))]);
        return $d;
    }

    /**
     * Rollover: the restored copy carries the original's pre-use review while unchanged; changing its instructions
     * makes it out of date; a copy of the copy still carries the first review; the rollover check is all green.
     */
    public function test_review_carries_over(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $d = $this->reviewed_course();
        $this->assertSame('reviewed', validation::tool_status((int) $d->assign->cmid)->status);

        $t2 = $this->backup_and_restore($d->course);
        $copy = array_values(get_fast_modinfo($t2)->get_instances_of('assign'))[0];
        $origin = rollover::origin((int) $copy->id);
        $this->assertEquals($d->assign->cmid, $origin->sourcecmid);
        $this->assertEquals($d->assign->cmid, $origin->origincmid);
        $review = validation::latest_preuse((int) $copy->id);
        $this->assertEquals($d->reviewid, $review->id);
        $this->assertEquals($copy->id, $review->carriedfor);
        $status = validation::tool_status((int) $copy->id);
        $this->assertSame('reviewed', $status->status);
        $this->assertTrue($status->carried);
        $this->assertStringContainsString('CHCCCS007 T1 2027', $status->line);

        $check = rollover::check($t2);
        $this->assertSame(['CHCCCS007 T1 2027'], array_values($check->sources));
        $row = $check->rows[(int) $copy->id];
        $this->assertSame(rollover::OK, $row->checks['tool'][0]);
        $this->assertSame(rollover::OK, $row->checks['review'][0]);
        $this->assertSame(rollover::OK, $row->checks['links'][0]);

        // A copy of the copy (Term 3) still carries the Term 1 review.
        $t3 = $this->backup_and_restore(get_course($t2));
        $copy3 = array_values(get_fast_modinfo($t3)->get_instances_of('assign'))[0];
        $this->assertEquals($d->assign->cmid, rollover::origin((int) $copy3->id)->origincmid);
        $this->assertSame('reviewed', validation::tool_status((int) $copy3->id)->status);

        // Changing the copy's instructions makes its carried review out of date (the original's stays current).
        $DB->set_field('assign', 'intro', 'Answer any three questions.', ['id' => $copy->instance]);
        rebuild_course_cache($t2, true);
        $this->assertSame('stale', validation::tool_status((int) $copy->id)->status);
        $this->assertSame(['instructions'], validation::tool_status((int) $copy->id)->changed);
        $this->assertSame('reviewed', validation::tool_status((int) $d->assign->cmid)->status);
        $this->assertSame(rollover::WARN, rollover::check($t2)->rows[(int) $copy->id]->checks['review'][0]);

        // Deleting the copy forgets where it came from.
        course_delete_module((int) $copy->id);
        $this->assertNull(rollover::origin((int) $copy->id));
    }

    /**
     * Checklist item mappings come across, pointing at the restored items.
     */
    public function test_checklist_mappings_restored(): void {
        global $DB;
        \report_evidencereporter\local\checklist_items::reset_cache();
        if (!\report_evidencereporter\local\checklist_items::is_installed()) {
            $this->markTestSkipped('The Checklist activity (mod_checklist) is not installed.');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        $d = $this->reviewed_course();
        $gen = $this->getDataGenerator();
        $checklist = $gen->create_module('checklist', ['course' => $d->course->id, 'name' => 'Observation']);
        $itemid = (int) $DB->insert_record('checklist_item', ['checklist' => $checklist->id, 'userid' => 0,
            'displaytext' => 'Greets client', 'position' => 1, 'itemoptional' => 0]);
        checklist_mappings::set_item((int) $checklist->cmid, $itemid, [(int) $d->criterion->get('id')]);

        $t2 = $this->backup_and_restore($d->course);
        $copy = array_values(get_fast_modinfo($t2)->get_instances_of('checklist'))[0];
        $maps = $DB->get_records(checklist_mappings::TABLE, ['cmid' => $copy->id]);
        $this->assertCount(1, $maps);
        $map = reset($maps);
        $this->assertNotEquals($itemid, (int) $map->itemid);
        $this->assertSame('Greets client', $DB->get_field('checklist_item', 'displaytext', ['id' => $map->itemid]));
        $this->assertSame((int) $copy->instance, (int) $DB->get_field('checklist_item', 'checklist', ['id' => $map->itemid]));
        $this->assertEquals($d->criterion->get('id'), $map->competencyid);
    }

    /**
     * An assignment's tasks come across with what they show, for the rollover check; the copy still carries the review.
     */
    public function test_assignment_tasks_restored(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $d = $this->reviewed_course();
        $criterion = (int) $d->criterion->get('id');
        assignment_tasks::save((int) $d->assign->cmid, [
            ['id' => 0, 'heading' => 'Part A', 'name' => 'Listen', 'competencyids' => [$criterion]],
            ['id' => 0, 'name' => 'Review', 'competencyids' => []],
        ]);
        $t2 = $this->backup_and_restore($d->course);
        $copy = array_values(get_fast_modinfo($t2)->get_instances_of('assign'))[0];
        $tasks = array_values(assignment_tasks::get((int) $copy->id));
        $this->assertSame(['Part A: Listen', 'Task 2: Review'], array_column($tasks, 'label'));
        $this->assertSame([$criterion], $tasks[0]->competencyids);
        $this->assertSame([], assignment_tasks::checks((int) $copy->id)->notlinked);
        $this->assertCount(2, assignment_tasks::get((int) $d->assign->cmid));
        $row = rollover::check($t2)->rows[(int) $copy->id];
        $this->assertSame(rollover::OK, $row->checks['checklist'][0]);

        assignment_tasks::save((int) $copy->id, []);
        $row = rollover::check($t2)->rows[(int) $copy->id];
        $this->assertSame(rollover::MISSING, $row->checks['checklist'][0]);
    }
}
