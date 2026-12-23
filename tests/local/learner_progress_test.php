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

#[\PHPUnit\Framework\Attributes\CoversClass(learner_progress::class)]
/**
 * Tests for a learner's own progress.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\learner_progress
 */
final class learner_progress_test extends \advanced_testcase {
    /** @var \stdClass Test data. */
    private \stdClass $d;

    /**
     * Three units in a course, an assignment for the second, a learner and a teacher.
     */
    private function setup_data(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        sms_export::reset_cache();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $scale = $gen->create_scale(['scale' => 'Not yet competent,Competent']);
        $config = json_encode([['scaleid' => $scale->id], ['id' => 2, 'scaledefault' => 1, 'proficient' => 1]]);
        $fw = $cgen->create_framework(['scaleid' => $scale->id, 'scaleconfiguration' => $config]);
        $d = new \stdClass();
        $d->course = $gen->create_course();
        $d->units = [];
        foreach (['U1', 'U2', 'U3'] as $code) {
            $d->units[$code] = (int) $cgen->create_competency(['competencyframeworkid' => $fw->get('id'),
                'idnumber' => $code, 'shortname' => 'Unit ' . $code])->get('id');
            $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => $code . '.1',
                'parentid' => $d->units[$code]]);
            $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $d->units[$code]]);
        }
        $d->assign = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Case study', 'grade' => 100]);
        $cgen->create_course_module_competency(['cmid' => $d->assign->cmid, 'competencyid' => $d->units['U2']]);
        $d->learner = $gen->create_and_enrol($d->course, 'student');
        $d->teacher = $gen->create_and_enrol($d->course, 'editingteacher');
        sms_export::reset_cache();
        $this->d = $d;
    }

    /**
     * Rated units show their result; others not started; staff aren't learners.
     */
    public function test_for_course(): void {
        $this->setup_data();
        $d = $this->d;
        $this->setAdminUser();
        \core_competency\api::grade_competency_in_course($d->course, $d->learner->id, $d->units['U1'], 2);
        \core_competency\api::grade_competency_in_course($d->course, $d->learner->id, $d->units['U3'], 1);

        $this->setUser($d->learner);
        $progress = learner_progress::for_course((int) $d->course->id, (int) $d->learner->id);
        $this->assertSame(3, $progress->total);
        $this->assertSame(1, $progress->achieved);
        $status = [];
        foreach ($progress->units as $unit) {
            $status[$unit->code] = $unit->status;
        }
        $this->assertSame(['U1' => 'competent', 'U2' => 'notstarted', 'U3' => 'notyetcompetent'], $status);
        $this->assertSame('Case study', $progress->units[1]->assessments[0]->name);
        $this->assertSame(1, $progress->counts['notstarted']);

        $this->assertTrue(learner_progress::is_learner((int) $d->course->id, (int) $d->learner->id));
        $this->assertFalse(learner_progress::is_learner((int) $d->course->id, (int) $d->teacher->id));
        $this->assertCount(1, learner_progress::for_user((int) $d->learner->id));
    }

    /**
     * Results the learner can't see yet show as Being marked; visible ones as Done or Resubmit.
     */
    public function test_assessment_state(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->setup_data();
        $d = $this->d;
        $this->setUser($d->learner);
        $cm = get_fast_modinfo($d->course->id)->get_cm($d->assign->cmid);
        $cell = fn($status) => (object) ['status' => $status];
        $state = fn($status) => learner_progress::assessment_state($cm, $cell($status), (int) $d->learner->id);
        $this->assertSame('marking', $state(marking::STATUS_TOMARK));
        $this->assertSame('marking', $state(marking::STATUS_NOTRELEASED));
        $this->assertSame('marking', $state(marking::STATUS_FEEDBACK), 'Not satisfactory, but no feedback yet');
        $this->assertSame('resubmit', $state(marking::STATUS_NOTSATISFACTORY));
        $last = (object) ['status' => marking::STATUS_NOTSATISFACTORY, 'noattemptsleft' => true];
        $this->assertSame('noattempts', learner_progress::assessment_state($cm, $last, (int) $d->learner->id));
        $this->assertSame('done', $state(marking::STATUS_SATISFACTORY));
        $this->assertSame('started', $state(marking::STATUS_INPROGRESS));
        $this->assertSame('notstarted', $state(marking::STATUS_NOTSUBMITTED));
        $this->assertSame('notstarted', learner_progress::assessment_state($cm, null, (int) $d->learner->id));

        // Hidden in the gradebook: the learner can't see it, so it's still being marked.
        $item = \grade_item::fetch(['courseid' => $d->course->id, 'itemtype' => 'mod', 'itemmodule' => 'assign',
            'iteminstance' => $d->assign->id, 'itemnumber' => 0]);
        $item->set_hidden(1);
        $this->assertSame('marking', $state(marking::STATUS_NOTSATISFACTORY));
        $this->assertSame('marking', $state(marking::STATUS_SATISFACTORY));
    }

    /**
     * A unit only reads "Being marked" once nothing is left to do.
     */
    public function test_unit_status(): void {
        $this->assertSame('notstarted', learner_progress::unit_status([]));
        $this->assertSame('notstarted', learner_progress::unit_status(['notstarted', 'notstarted']));
        $this->assertSame('resubmit', learner_progress::unit_status(['resubmit', 'marking', 'notstarted']));
        $this->assertSame('resubmit', learner_progress::unit_status(['noattempts', 'resubmit']));
        $this->assertSame('noattempts', learner_progress::unit_status(['noattempts', 'done', 'notstarted']));
        $this->assertSame('inprogress', learner_progress::unit_status(['marking', 'notstarted', 'done']));
        $this->assertSame('inprogress', learner_progress::unit_status(['started', 'done']));
        $this->assertSame('marking', learner_progress::unit_status(['marking', 'done']));
        $this->assertSame('marking', learner_progress::unit_status(['done', 'done']));
    }

    /**
     * The unit code is not repeated when the short name starts with it.
     */
    public function test_unit_name(): void {
        $name = 'CUADES413 Develop and extend design skills and practice';
        $this->assertSame('Develop and extend design skills and practice', learner_progress::unit_name('CUADES413', $name));
        $name = 'CHCDIV001 - Work with diverse people';
        $this->assertSame('Work with diverse people', learner_progress::unit_name('CHCDIV001', $name));
        $this->assertSame('Work with diverse people', learner_progress::unit_name('CHCDIV001', 'Work with diverse people'));
        $this->assertSame('CHCDIV001', learner_progress::unit_name('CHCDIV001', 'CHCDIV001'));
    }
}
