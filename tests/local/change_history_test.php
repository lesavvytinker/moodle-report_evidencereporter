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

namespace report_evidencereporter\local;

use stdClass;

#[\PHPUnit\Framework\Attributes\CoversClass(change_history::class)]
/**
 * Tests for the change history (tamper evidence).
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\change_history
 */
final class change_history_test extends \advanced_testcase {
    /**
     * A unit (unit > criterion, scale Not yet competent / Competent) with its criterion in a course, an assignment
     * assessing it, a teacher and a learner.
     *
     * @return stdClass
     */
    private function setup_data(): stdClass {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $scale = $gen->create_scale(['scale' => 'Not yet competent,Competent']);
        $config = json_encode([['scaleid' => $scale->id], ['id' => 2, 'scaledefault' => 1, 'proficient' => 1]]);
        $d = new stdClass();
        $d->course = $gen->create_course();
        $fw = $cgen->create_framework(['shortname' => 'U1', 'idnumber' => 'U1-FW', 'scaleid' => $scale->id,
            'scaleconfiguration' => $config]);
        $d->unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'U1',
            'shortname' => 'Unit one']);
        $d->pc = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'U1.PC1',
            'shortname' => 'Criterion', 'parentid' => $d->unit->get('id')]);
        $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $d->pc->get('id')]);
        $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $d->unit->get('id')]);
        $d->teacher = $gen->create_and_enrol($d->course, 'editingteacher', ['firstname' => 'Tess', 'lastname' => 'Teacher']);
        $d->learner = $gen->create_and_enrol($d->course, 'student', ['firstname' => 'Ann', 'lastname' => 'Learner']);
        $assign = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Task', 'grade' => 100]);
        $cgen->create_course_module_competency(['cmid' => $assign->cmid, 'competencyid' => $d->pc->get('id')]);
        $d->cm = get_fast_modinfo($d->course->id)->get_cm($assign->cmid);
        $d->item = \grade_item::fetch(['courseid' => $d->course->id, 'itemtype' => 'mod', 'itemmodule' => 'assign',
            'iteminstance' => $assign->id, 'itemnumber' => 0]);
        return $d;
    }

    /**
     * Grade the learner and backdate the history record.
     *
     * @param stdClass $d
     * @param float $grade
     * @param string $feedback
     * @param int $time
     */
    private function grade(stdClass $d, float $grade, string $feedback, int $time): void {
        global $DB;
        $d->item->update_final_grade((int) $d->learner->id, $grade, 'test', $feedback, FORMAT_HTML, (int) $d->teacher->id);
        $latest = $DB->get_records(
            'grade_grades_history',
            ['itemid' => $d->item->id, 'userid' => $d->learner->id],
            'id DESC',
            'id',
            0,
            1
        );
        $DB->set_field('grade_grades_history', 'timemodified', $time, ['id' => key($latest)]);
    }

    /**
     * Each grade and feedback change is listed oldest first, with who made it and the before and after.
     */
    public function test_grade_changes(): void {
        $d = $this->setup_data();
        $this->grade($d, 40, 'Needs more detail', time() - 3000);
        $this->grade($d, 75, 'Now meets the criteria', time() - 2000);

        $changes = change_history::grade_changes((int) $d->learner->id, $d->cm);
        $this->assertCount(2, $changes);
        $this->assertSame('Tess Teacher', $changes[0]->by);
        $this->assertSame('Needs more detail', $changes[0]->feedbackafter);
        $this->assertSame($changes[0]->gradeafter, $changes[1]->gradebefore);
        $this->assertNotSame($changes[1]->gradebefore, $changes[1]->gradeafter);
        $this->assertSame('Needs more detail', $changes[1]->feedbackbefore);
        $this->assertSame('Now meets the criteria', $changes[1]->feedbackafter);
        $this->assertFalse($changes[1]->aftersignoff);
        $this->assertNull(change_history::signed_off_time((int) $d->learner->id, $d->cm));
    }

    /**
     * Changes made after the unit was signed off are flagged, and the rating is in the evidence log.
     */
    public function test_after_signoff(): void {
        global $DB;
        $d = $this->setup_data();
        $now = time();
        $this->grade($d, 75, 'Meets the criteria', $now - 3000);
        $this->setAdminUser();
        \core_competency\api::grade_competency_in_course($d->course, (int) $d->learner->id, (int) $d->unit->get('id'), 2);
        $DB->set_field('competency_evidence', 'timecreated', $now - 2000);
        $this->grade($d, 45, 'Changed later', $now - 1000);

        $this->assertSame($now - 2000, change_history::signed_off_time((int) $d->learner->id, $d->cm));
        $changes = change_history::grade_changes((int) $d->learner->id, $d->cm);
        $this->assertFalse($changes[0]->aftersignoff);
        $this->assertTrue($changes[1]->aftersignoff);

        $log = change_history::evidence_log((int) $d->learner->id, change_history::competency_ids($d->cm));
        $ratings = array_values(array_filter($log, fn($e) => $e->grade === 'Competent'));
        $this->assertCount(1, $ratings);
        $this->assertStringContainsString('U1', $ratings[0]->competency);

        $html = change_history::html((int) $d->learner->id, $d->cm);
        $this->assertStringContainsString(get_string('historyaftersignoff', 'report_evidencereporter'), $html);
        $this->assertStringContainsString('Changed later', $html);
        $this->assertStringNotContainsString('Changed later', change_history::html(
            (int) $d->learner->id,
            $d->cm,
            null,
            true,
            false
        ), 'Left out when the pack has no feedback');
    }

    /**
     * Redaction applies to staff names and the learner's name in feedback.
     */
    public function test_redaction(): void {
        $d = $this->setup_data();
        $this->grade($d, 75, 'Well done Ann Learner', time() - 3000);
        $identity = identity::from_flags($d->learner, ['redactname' => 1, 'redactstaff' => 1]);
        $changes = change_history::grade_changes((int) $d->learner->id, $d->cm, $identity);
        $this->assertStringNotContainsString('Tess', $changes[0]->by);
        $this->assertStringNotContainsString('Ann Learner', $changes[0]->feedbackafter);
    }

    /**
     * A grade history lifetime is warned about; Never delete is not.
     */
    public function test_history_lifetime(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->gradehistorylifetime = 0;
        $this->assertNull(change_history::history_lifetime());
        $CFG->gradehistorylifetime = 365;
        $this->assertSame(365, change_history::history_lifetime());
    }
}
