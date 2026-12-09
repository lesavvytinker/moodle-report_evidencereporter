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

use core_competency\course_competency;
use core_competency\user_competency_course;
use stdClass;

#[\PHPUnit\Framework\Attributes\CoversClass(signoff::class)]
/**
 * Tests for signing off units in bulk.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\signoff
 */
final class signoff_test extends \advanced_testcase {
    /**
     * Two unit frameworks (unit > element > criterion, scale Not yet competent / Competent), a course with each unit's
     * criterion (not the unit), an assignment per unit (pass mark 50), a teacher and two learners.
     *
     * @return stdClass
     */
    private function setup_data(): stdClass {
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        set_config('releasehold', 0, 'report_evidencereporter');
        sms_export::reset_cache();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $scale = $gen->create_scale(['scale' => 'Not yet competent,Competent']);
        $config = json_encode([['scaleid' => $scale->id], ['id' => 2, 'scaledefault' => 1, 'proficient' => 1]]);
        $d = new stdClass();
        $d->course = $gen->create_course();
        $d->units = [];
        $d->pcs = [];
        foreach (['U1', 'U2'] as $code) {
            $fw = $cgen->create_framework(['shortname' => $code, 'idnumber' => $code . '-FW', 'scaleid' => $scale->id,
                'scaleconfiguration' => $config]);
            $unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => $code,
                'shortname' => 'Unit ' . $code]);
            $element = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => $code . '.E1',
                'parentid' => $unit->get('id')]);
            $pc = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => $code . '.E1.PC1.1',
                'parentid' => $element->get('id')]);
            $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $pc->get('id')]);
            $d->units[$code] = (int) $unit->get('id');
            $d->pcs[$code] = (int) $pc->get('id');
        }
        $d->teacher = $gen->create_and_enrol($d->course, 'editingteacher');
        $d->ann = $gen->create_and_enrol($d->course, 'student', ['firstname' => 'Ann', 'lastname' => 'Learner']);
        $d->ben = $gen->create_and_enrol($d->course, 'student', ['firstname' => 'Ben', 'lastname' => 'Learner']);
        $d->assign = [];
        foreach (['U1', 'U2'] as $code) {
            $assign = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Task ' . $code, 'grade' => 100]);
            $cgen->create_course_module_competency(['cmid' => $assign->cmid, 'competencyid' => $d->pcs[$code]]);
            $item = \grade_item::fetch(['courseid' => $d->course->id, 'itemtype' => 'mod', 'itemmodule' => 'assign',
                'iteminstance' => $assign->id, 'itemnumber' => 0]);
            $item->gradepass = 50;
            $item->update();
            $d->assign[$code] = $assign;
        }
        return $d;
    }

    /**
     * Grade an assignment for a learner.
     *
     * @param stdClass $assign
     * @param stdClass $user
     * @param float $grade
     */
    private function grade(stdClass $assign, stdClass $user, float $grade): void {
        global $DB;
        $DB->insert_record('assign_submission', ['assignment' => $assign->id, 'userid' => $user->id, 'status' => 'submitted',
            'latest' => 1, 'attemptnumber' => 0, 'groupid' => 0, 'timecreated' => time() - 3 * DAYSECS,
            'timemodified' => time() - 3 * DAYSECS]);
        $gradeid = $DB->insert_record('assign_grades', ['assignment' => $assign->id, 'userid' => $user->id,
            'attemptnumber' => 0, 'grader' => 2, 'grade' => $grade, 'timecreated' => time() - DAYSECS,
            'timemodified' => time() - DAYSECS]);
        $DB->insert_record('assignfeedback_comments', ['assignment' => $assign->id, 'grade' => $gradeid,
            'commenttext' => 'Feedback', 'commentformat' => FORMAT_HTML]);
    }

    /**
     * Units only delivered through their criteria can't be rated until they're added to the course, set to Do nothing.
     */
    public function test_link_units(): void {
        $d = $this->setup_data();
        $this->setAdminUser();
        $this->assertEqualsCanonicalizing(
            array_values($d->units),
            array_keys(signoff::get_unlinked_units((int) $d->course->id))
        );
        $this->assertSame(2, signoff::link_units((int) $d->course->id, array_values($d->units)));
        $this->assertSame([], signoff::get_unlinked_units((int) $d->course->id));
        foreach ($d->units as $unitid) {
            $record = course_competency::get_record(['courseid' => $d->course->id, 'competencyid' => $unitid]);
            $this->assertSame(course_competency::OUTCOME_NONE, (int) $record->get('ruleoutcome'));
        }
        $this->assertSame(0, signoff::link_units((int) $d->course->id, array_values($d->units)), 'Already there');
        $this->assertSame(2, signoff::competent_grade($d->units['U1']));
    }

    /**
     * Ready units are rated Competent with the note; others are skipped unless the user may sign off any unit.
     */
    public function test_sign_off(): void {
        $d = $this->setup_data();
        $courseid = (int) $d->course->id;
        $this->setAdminUser();
        signoff::link_units($courseid, array_values($d->units));
        // Ann has passed both; Ben has failed U1 and not done U2.
        $this->grade($d->assign['U1'], $d->ann, 80);
        $this->grade($d->assign['U2'], $d->ann, 90);
        $this->grade($d->assign['U1'], $d->ben, 30);

        $this->setUser($d->teacher);
        $this->assertTrue(signoff::can_sign_off(\context_course::instance($courseid)));
        // Satisfactory, but RA and LLN aren't recorded: waiting on those, and not signed off.
        $grid = signoff::grid($courseid);
        $this->assertTrue($grid->rows[0]->units[$d->units['U1']]->readypending);
        $result = signoff::sign_off($courseid, [[$d->ann->id, $d->units['U1']]], '');
        $this->assertSame('notready', $result->skipped[0][2]);
        $modinfo = get_fast_modinfo($d->course);
        foreach (['U1', 'U2'] as $code) {
            declarations::save($modinfo->get_cm($d->assign[$code]->cmid), [
                $d->ann->id => ['ra' => false, 'radetails' => '', 'lln' => false, 'llndetails' => '']]);
        }
        $grid = signoff::grid($courseid);
        $this->assertSame(['Ann', 'Ben'], array_map(fn($r) => $r->user->firstname, $grid->rows));
        $ann = $grid->rows[0]->units;
        $ben = $grid->rows[1]->units;
        $this->assertTrue($ann[$d->units['U1']]->ready);
        $this->assertTrue($ann[$d->units['U2']]->ready);
        $this->assertFalse($ben[$d->units['U1']]->ready);
        $this->assertSame(1, $ben[$d->units['U1']]->waiting);

        $result = signoff::sign_off($courseid, [
            [$d->ann->id, $d->units['U1']], [$d->ann->id, $d->units['U2']], [$d->ben->id, $d->units['U1']],
        ], 'Evidence reviewed');
        $this->assertSame(2, $result->done);
        $this->assertSame([[(int) $d->ben->id, $d->units['U1'], 'notready']], $result->skipped);
        foreach (['U1', 'U2'] as $code) {
            $ucc = user_competency_course::get_record(['userid' => $d->ann->id, 'courseid' => $courseid,
                'competencyid' => $d->units[$code]]);
            $this->assertSame(2, (int) $ucc->get('grade'));
            $this->assertSame(1, (int) $ucc->get('proficiency'));
        }
        $grid = signoff::grid($courseid);
        $this->assertTrue($grid->rows[0]->units[$d->units['U1']]->rated);
        $this->assertSame('Competent', $grid->rows[0]->units[$d->units['U1']]->ratingtext);

        // Again: already rated.
        $result = signoff::sign_off($courseid, [[$d->ann->id, $d->units['U1']]], '');
        $this->assertSame(0, $result->done);
        $this->assertSame('alreadyrated', $result->skipped[0][2]);

        // A manager may sign off a unit that isn't ready.
        $this->setAdminUser();
        $result = signoff::sign_off($courseid, [[$d->ben->id, $d->units['U1']]], 'Assessor judgement');
        $this->assertSame(1, $result->done);
    }

    /**
     * A unit granted through RPL in the RPL course shows as RPL granted in the unit's own course: not ready, not
     * waiting, and not signed off again there. In the RPL course itself, nothing changes.
     */
    public function test_rpl_elsewhere(): void {
        $d = $this->setup_data();
        $courseid = (int) $d->course->id;
        $this->setAdminUser();
        signoff::link_units($courseid, array_values($d->units));
        set_config('smsrplcourses', 'RPL', 'report_evidencereporter');
        $rplcourse = $this->getDataGenerator()->create_course(['shortname' => 'RPL CERT T1 2027']);
        sms_export::reset_cache();
        $this->getDataGenerator()->enrol_user($d->ben->id, $rplcourse->id, 'student');
        $this->getDataGenerator()->get_plugin_generator('core_competency')->create_course_competency(
            ['courseid' => $rplcourse->id, 'competencyid' => $d->units['U2']]
        );
        \core_competency\api::grade_competency_in_course($rplcourse, $d->ben->id, $d->units['U2'], 2);

        $grid = signoff::grid($courseid);
        $ben = $grid->rows[1]->units;
        $this->assertSame((int) $rplcourse->id, $ben[$d->units['U2']]->rpl->courseid);
        $this->assertFalse($ben[$d->units['U2']]->ready);
        $this->assertSame(0, $ben[$d->units['U2']]->waiting);
        $this->assertNull($ben[$d->units['U1']]->rpl);
        $this->assertNotContains($d->units['U2'], $grid->rows[1]->ready);
        $result = signoff::sign_off($courseid, [[$d->ben->id, $d->units['U2']]], '');
        $this->assertSame('rpl', $result->skipped[0][2]);

        // The RPL course shows its own rating, not "RPL granted".
        $rplgrid = signoff::grid((int) $rplcourse->id);
        $this->assertNull($rplgrid->rows[0]->units[$d->units['U2']]->rpl ?? null);
        $this->assertTrue($rplgrid->rows[0]->units[$d->units['U2']]->rated);
    }

    /**
     * Without the right to rate, nothing is signed off.
     */
    public function test_needs_rating_capability(): void {
        $d = $this->setup_data();
        $this->setAdminUser();
        signoff::link_units((int) $d->course->id, array_values($d->units));
        $this->setUser($d->ann);
        $this->assertFalse(signoff::can_sign_off(\context_course::instance($d->course->id)));
        $this->expectException(\required_capability_exception::class);
        signoff::sign_off((int) $d->course->id, [[$d->ann->id, $d->units['U1']]], '');
    }
}
