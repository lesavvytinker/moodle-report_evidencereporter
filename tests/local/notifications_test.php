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

#[\PHPUnit\Framework\Attributes\CoversClass(notifications::class)]
/**
 * Tests for notifications: whose turn it is, tools changed after their pre-use review, and the daily summary.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\notifications
 * @covers     \report_evidencereporter\local\daily_summary
 * @covers     \report_evidencereporter\local\tool_fingerprint
 */
final class notifications_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        set_config('watchfrom', 0, 'report_evidencereporter');
        $this->preventResetByRollback();
    }

    /**
     * A running course with an assignment linked to a criterion, a compliance manager (Mia), a course builder (Colin)
     * and a validator (Vera).
     *
     * @return stdClass
     */
    private function setup_course(): stdClass {
        global $DB;
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $d = new stdClass();
        $d->course = $gen->create_course(['fullname' => 'CHCCCS007 T1 2027', 'startdate' => time() - 10 * DAYSECS]);
        $fw = $cgen->create_framework();
        $unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'CHCCCS007']);
        $d->pc = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => '1.1',
            'parentid' => $unit->get('id')]);
        $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $d->pc->get('id')]);
        $d->task = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Assessment 1', 'grade' => 100,
            'intro' => 'Plan a program.']);
        $cgen->create_course_module_competency(['cmid' => $d->task->cmid, 'competencyid' => $d->pc->get('id')]);
        tool_details::save((int) $d->task->cmid, (object) ['toolversion' => '1.0', 'conditions' => 'Simulated workplace.',
            'instructions' => 'Mark against the criteria.']);

        $d->mia = $gen->create_user(['firstname' => 'Mia', 'lastname' => 'Manager']);
        $roleid = $gen->create_role(['shortname' => 'compliance']);
        assign_capability(validation::CAPABILITY, CAP_ALLOW, $roleid, \context_system::instance()->id);
        role_assign($roleid, $d->mia->id, \context_system::instance()->id);
        $d->colin = $gen->create_and_enrol($d->course, 'editingteacher', ['firstname' => 'Colin', 'lastname' => 'Builder']);
        $d->vera = $gen->create_user(['firstname' => 'Vera', 'lastname' => 'Validator']);
        $DB->set_field('course_modules', 'added', time() - 20 * DAYSECS, ['id' => $d->task->cmid]);
        return $d;
    }

    /**
     * Run a pre-use review of the task with Vera, every check met unless one is given as not met; Vera confirms.
     *
     * @param stdClass $d
     * @param string $notmet A check that isn't met, or ''
     * @return int Validation ID
     */
    private function review(stdClass $d, string $notmet = ''): int {
        $this->setAdminUser();
        $id = validation::create_preuse('Pre-use review: Assessment 1', (int) $d->task->cmid);
        validation::add_validator($id, (object) ['userid' => $d->vera->id]);
        foreach (array_keys(tool_review::CHECKS) as $check) {
            validation::set_check($id, $check, $check === $notmet ? 'no' : 'yes', $check === $notmet ? 'Fix it.' : '');
        }
        $this->setUser($d->vera);
        validation::declare_independence((int) validation::get_validators($id)[0]->id, (object) []);
        validation::confirm((int) validation::get_validators($id)[0]->id);
        $this->setAdminUser();
        $this->assertSame([], validation::finalise($id));
        return $id;
    }

    /**
     * Messages sent, as "name to user: subject".
     *
     * @param \phpunit_message_sink $sink
     * @return string[]
     */
    private function sent(\phpunit_message_sink $sink): array {
        $lines = [];
        foreach ($sink->get_messages() as $m) {
            $lines[] = $m->eventtype . ' to ' . fullname(\core_user::get_user($m->useridto)) . ': ' . $m->subject;
        }
        $sink->clear();
        sort($lines);
        return $lines;
    }

    /**
     * Colin asks for a review: Mia is told. Vera confirms: the recorder is told. Finalised with a check not met: Colin is
     * told changes are needed, and the request is cleared.
     */
    public function test_review_handoffs(): void {
        $d = $this->setup_course();
        $sink = $this->redirectMessages();

        $this->setUser($d->colin);
        tool_details::save_from_form((object) ['coursemodule' => $d->task->cmid, 'modulename' => 'assign',
            'ertool_toolversion' => '1.0', 'ertool_requestreview' => 1]);
        $this->assertSame(['handoff to Mia Manager: Pre-use review asked for: Assessment 1'], $this->sent($sink));
        $this->assertSame('Colin Builder', tool_details::review_request((int) $d->task->cmid)->name);

        $this->review($d, 'fairness');
        $this->assertSame([
            'handoff to Admin User: Ready to finalise: Pre-use review: Assessment 1',
            'handoff to Colin Builder: Changes needed: Assessment 1',
            'validationconfirm to Vera Validator: Please confirm the validation "Pre-use review: Assessment 1"',
        ], $this->sent($sink));
        $this->assertNull(tool_details::review_request((int) $d->task->cmid));
    }

    /**
     * Changing the grade to pass and the instructions after the review: the status says what changed, and the watch
     * tells Mia, Vera and Colin once.
     */
    public function test_tool_changed(): void {
        $d = $this->setup_course();
        $this->review($d);
        $this->assertSame('reviewed', validation::tool_status((int) $d->task->cmid)->status);
        $sink = $this->redirectMessages();
        $this->assertSame(0, notifications::watch_tools());

        $item = \grade_item::fetch(['courseid' => $d->course->id, 'itemtype' => 'mod', 'itemmodule' => 'assign',
            'iteminstance' => $d->task->id, 'itemnumber' => 0]);
        $item->gradepass = 60;
        $item->update();
        $status = validation::tool_status((int) $d->task->cmid);
        $this->assertSame('stale', $status->status);
        $this->assertSame(['grade'], $status->changed);

        $this->assertSame(3, notifications::watch_tools());
        $this->assertSame([
            'toolchanged to Colin Builder: Changed after its pre-use review: Assessment 1',
            'toolchanged to Mia Manager: Changed after its pre-use review: Assessment 1',
            'toolchanged to Vera Validator: Changed after its pre-use review: Assessment 1',
        ], $this->sent($sink));
        $this->assertSame(0, notifications::watch_tools(), 'Told once for the same change');

        global $DB;
        $DB->set_field('assign', 'intro', 'Plan and cost a program.', ['id' => $d->task->id]);
        \course_modinfo::purge_course_cache((int) $d->course->id);
        $this->assertSame(['instructions', 'grade'], validation::tool_status((int) $d->task->cmid)->changed);
        $this->assertSame(3, notifications::watch_tools(), 'A further change is a new message');
    }

    /**
     * An assessment added to the running course with no review: Mia and Colin are told once.
     */
    public function test_unreviewed_assessment(): void {
        $d = $this->setup_course();
        $sink = $this->redirectMessages();
        $this->assertSame(0, notifications::watch_tools(), 'Added before the course started');

        $new = $this->getDataGenerator()->create_module('assign', ['course' => $d->course->id, 'name' => 'Assessment 2']);
        $this->getDataGenerator()->get_plugin_generator('core_competency')->create_course_module_competency(
            ['cmid' => $new->cmid, 'competencyid' => $d->pc->get('id')]
        );
        $this->assertSame(2, notifications::watch_tools());
        $this->assertSame([
            'toolchanged to Colin Builder: New assessment with no pre-use review: Assessment 2',
            'toolchanged to Mia Manager: New assessment with no pre-use review: Assessment 2',
        ], $this->sent($sink));
        $this->assertSame(0, notifications::watch_tools());
    }

    /**
     * An action given to Colin in the register: he's told straight away, and it's in his summary when it comes due,
     * once.
     */
    public function test_actions_and_summary(): void {
        $d = $this->setup_course();
        $this->setAdminUser();
        $sink = $this->redirectMessages();
        improvements::create((object) ['source' => 'feedback', 'finding' => 'Instructions unclear',
            'action' => 'Rewrite Part B instructions', 'ownerid' => $d->colin->id, 'duedate' => time() + 3 * DAYSECS]);
        $this->assertSame(['handoff to Colin Builder: Action for you: Continuous improvement register'], $this->sent($sink));

        (new daily_summary())->run();
        $messages = $sink->get_messages();
        $colin = array_values(array_filter($messages, fn($m) => (int) $m->useridto === (int) $d->colin->id));
        $this->assertCount(1, $colin);
        $this->assertSame('dailysummary', $colin[0]->eventtype);
        $this->assertStringContainsString('Rewrite Part B instructions', $colin[0]->fullmessage);
        $mia = array_values(array_filter($messages, fn($m) => (int) $m->useridto === (int) $d->mia->id));
        $this->assertCount(1, $mia, 'Mia: the course has a tool with no pre-use review');
        $this->assertStringContainsString('Assessment 1', $mia[0]->fullmessage);
        $sink->clear();

        $summary = new daily_summary(time() + HOURSECS);
        $summary->run();
        $this->assertSame([], $summary->get_lines(), 'Nothing new since this morning');
        $summary = new daily_summary(time() + 8 * DAYSECS);
        $summary->run();
        $this->assertArrayHasKey((int) $d->colin->id, $summary->get_lines(), 'Overdue now: mentioned again');
    }
}
