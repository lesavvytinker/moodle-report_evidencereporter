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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use report_evidencereporter\privacy\provider;

#[\PHPUnit\Framework\Attributes\CoversClass(appeals::class)]
/**
 * Tests for assessment appeals: lodging with the decision kept, an independent reviewer, the outcome and who's told,
 * withdrawal, referral, due dates, the record, the daily summary and privacy.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\appeals
 */
final class appeals_test extends \advanced_testcase {
    /**
     * A course with a learner, two assessors and a manager, and an assignment Asha graded.
     *
     * @return \stdClass
     */
    private function setup_data(): \stdClass {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $d = new \stdClass();
        $d->course = $gen->create_course();
        $d->learner = $gen->create_and_enrol($d->course, 'student', ['firstname' => 'Ruby', 'lastname' => 'Reyes']);
        $d->asha = $gen->create_and_enrol($d->course, 'teacher', ['firstname' => 'Asha', 'lastname' => 'Assessor']);
        $d->ben = $gen->create_and_enrol($d->course, 'teacher', ['firstname' => 'Ben', 'lastname' => 'Assessor']);
        $d->mia = $gen->create_and_enrol($d->course, 'editingteacher', ['firstname' => 'Mia', 'lastname' => 'Manager']);
        $d->assign = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Case study', 'grade' => 100]);
        $this->setUser($d->asha);
        $grade = ['userid' => $d->learner->id, 'rawgrade' => 40];
        grade_update('mod/assign', $d->course->id, 'mod', 'assign', $d->assign->instance, 0, $grade);
        return $d;
    }

    /**
     * Lodge an appeal against the assignment for the learner.
     *
     * @param \stdClass $d
     * @param string $grounds
     * @return int
     */
    private function lodge(\stdClass $d, string $grounds): int {
        return appeals::lodge((int) $d->course->id, (int) $d->learner->id, (int) $d->assign->cmid, 0, $grounds);
    }

    /**
     * Lodging keeps the decision, who made it and the due date; the managers are told; staff can lodge for a learner.
     */
    public function test_lodge(): void {
        $d = $this->setup_data();
        $this->setUser($d->learner);
        $sink = $this->redirectMessages();
        $id = $this->lodge($d, 'I answered question 4 as asked.');
        $messages = $sink->get_messages();
        $sink->close();
        $appeal = appeals::get($id);
        $this->assertSame(appeals::LODGED, $appeal->status);
        $this->assertStringContainsString('40', $appeal->decision);
        $this->assertEquals($d->asha->id, $appeal->assessorid);
        $this->assertEquals($d->learner->id, $appeal->lodgedby);
        $this->assertEqualsWithDelta(time() + 21 * DAYSECS, (int) $appeal->duedate, 5);
        $this->assertSame('Case study', appeals::subject($appeal));
        // Mia (manages appeals in the course) is told; Asha (made the decision) and Ruby aren't.
        $to = array_map(fn($m) => (int) $m->useridto, $messages);
        $this->assertContains((int) $d->mia->id, $to);
        $this->assertNotContains((int) $d->asha->id, $to);
        $this->assertNotContains((int) $d->learner->id, $to);

        // Nothing to appeal, or no grounds.
        foreach ([[0, 0, 'Grounds'], [(int) $d->assign->cmid, 0, ' ']] as [$cmid, $unit, $grounds]) {
            try {
                appeals::lodge((int) $d->course->id, (int) $d->learner->id, $cmid, $unit, $grounds);
                $this->fail('Should be refused');
            } catch (\invalid_parameter_exception $e) {
                $this->assertStringContainsString('grounds', $e->getMessage());
            }
        }

        // Staff lodging for the learner.
        set_config('appealdays', 10, 'report_evidencereporter');
        $this->setUser($d->mia);
        $id2 = $this->lodge($d, 'Phoned in.');
        $appeal2 = appeals::get($id2);
        $this->assertEquals($d->mia->id, $appeal2->lodgedby);
        $this->assertEqualsWithDelta(time() + 10 * DAYSECS, (int) $appeal2->duedate, 5);
    }

    /**
     * The reviewer can't be the assessor or the learner; the assessor can't decide; the reviewer decides and the learner
     * is told; then it can be referred for independent review but not decided again.
     */
    public function test_review_and_decide(): void {
        $d = $this->setup_data();
        $this->setUser($d->learner);
        $appeal = appeals::get($this->lodge($d, 'Grounds'));
        $this->setUser($d->mia);
        $reviewers = appeals::possible_reviewers($appeal);
        $this->assertArrayHasKey((int) $d->ben->id, $reviewers);
        $this->assertArrayNotHasKey((int) $d->asha->id, $reviewers);
        $this->assertArrayNotHasKey((int) $d->learner->id, $reviewers);
        foreach ([(int) $d->asha->id, (int) $d->learner->id] as $wrong) {
            try {
                appeals::assign($appeal, $wrong);
                $this->fail('Not independent');
            } catch (\moodle_exception $e) {
                $this->assertSame('appealreviewerindependent', $e->errorcode);
            }
        }
        $this->assertFalse(appeals::can_decide($appeal), 'No reviewer yet');

        $sink = $this->redirectMessages();
        appeals::assign($appeal, (int) $d->ben->id);
        $this->assertSame([(int) $d->ben->id], array_map(fn($m) => (int) $m->useridto, $sink->get_messages()));
        $sink->clear();
        $appeal = appeals::get((int) $appeal->id);
        $this->assertSame(appeals::REVIEW, $appeal->status);

        $this->setUser($d->asha);
        $this->assertFalse(appeals::can_decide($appeal), 'The assessor never decides');
        $this->setUser($d->learner);
        $this->assertFalse(appeals::can_decide($appeal));
        $this->assertTrue(appeals::can_view($appeal));

        $this->setUser($d->ben);
        $this->assertTrue(appeals::can_view($appeal));
        $this->assertTrue(appeals::can_decide($appeal));
        appeals::decide($appeal, true, 'Question 4 meets the criterion.', 'Reassessed by Ben by 2 April.');
        $messages = $sink->get_messages();
        $sink->close();
        $this->assertCount(1, $messages);
        $this->assertEquals($d->learner->id, $messages[0]->useridto);
        $this->assertStringContainsString('Upheld', $messages[0]->subject);
        $appeal = appeals::get((int) $appeal->id);
        $this->assertSame(appeals::UPHELD, $appeal->status);
        $this->assertGreaterThan(0, (int) $appeal->timenotified);
        $this->assertSame(0, appeals::days_taken($appeal));
        $this->assertFalse(appeals::can_decide($appeal), 'Decided once');

        try {
            appeals::withdraw($appeal, 'x');
            $this->fail('Closed');
        } catch (\moodle_exception $e) {
            $this->assertSame('appealclosed', $e->errorcode);
        }
        appeals::refer($appeal, 'National Training Complaints Hotline', 'Learner asked on 5 April.');
        $appeal = appeals::get((int) $appeal->id);
        $this->assertSame('National Training Complaints Hotline', $appeal->externalto);
    }

    /**
     * Withdrawing; overdue; counts and unit matching for the compliance dashboard; the daily summary.
     */
    public function test_withdraw_overdue_and_summary(): void {
        $d = $this->setup_data();
        $this->setUser($d->learner);
        $a1 = appeals::get($this->lodge($d, 'One'));
        $a2 = appeals::get(appeals::lodge((int) $d->course->id, (int) $d->learner->id, 0, 999, 'Two'));
        $a3 = appeals::get($this->lodge($d, 'Three'));
        appeals::withdraw($a3, 'Sorted with the trainer.');
        $this->assertSame(appeals::WITHDRAWN, appeals::get((int) $a3->id)->status);

        $this->setUser($d->mia);
        appeals::assign($a1, (int) $d->ben->id);
        $later = time() + 22 * DAYSECS;
        $this->assertTrue(appeals::overdue(appeals::get((int) $a1->id), $later));
        $this->assertFalse(appeals::overdue(appeals::get((int) $a1->id)));

        $unit = appeals::for_unit(999, [(int) $d->course->id], []);
        $this->assertSame([(int) $a2->id], array_map('intval', array_keys($unit)));
        $bycm = appeals::for_unit(5, [(int) $d->course->id], [(int) $d->assign->cmid]);
        $this->assertCount(2, $bycm, 'The open and the withdrawn appeal on the assessment');
        $counts = appeals::counts(appeals::for_course((int) $d->course->id), $later);
        $this->assertSame(3, $counts->total);
        $this->assertSame(2, $counts->open);
        $this->assertSame(2, $counts->overdue);

        $summary = new daily_summary($later);
        $sink = $this->redirectMessages();
        $summary->run();
        $sink->close();
        $lines = $summary->get_lines();
        $this->assertNotEmpty($lines[(int) $d->ben->id]['appeals']);
        $this->assertStringContainsString('overdue', \core_text::strtolower($lines[(int) $d->ben->id]['appeals'][0]->text));
    }

    /**
     * The record for evidence packs, with names hidden; privacy export, anonymise and delete.
     */
    public function test_record_and_privacy(): void {
        global $DB;
        $d = $this->setup_data();
        $this->setUser($d->learner);
        $appeal = appeals::get($this->lodge($d, 'Ruby says question 4 was right.'));
        $this->setUser($d->mia);
        appeals::assign($appeal, (int) $d->ben->id);
        $this->setUser($d->ben);
        appeals::decide(appeals::get((int) $appeal->id), false, 'The criterion asks for two examples.', '');
        $appeal = appeals::get((int) $appeal->id);

        $html = appeals::record_html([$appeal]);
        foreach (['Case study', 'Asha Assessor', 'Ben Assessor', 'Not upheld', 'two examples', 'question 4'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $identity = identity::from_flags(\core_user::get_user($d->learner->id), ['redactname' => 1, 'redactstaff' => 1]);
        $html = appeals::record_html([$appeal], $identity);
        $this->assertStringNotContainsString('Asha', $html);
        $this->assertStringNotContainsString('Ben Assessor', $html);
        $this->assertStringNotContainsString('Ruby', $html);

        $context = \context_course::instance($d->course->id);
        $contexts = fn($user) => array_map('intval', provider::get_contexts_for_userid((int) $user->id)->get_contextids());
        $this->assertContains((int) $context->id, $contexts($d->learner));
        $this->assertContains((int) $context->id, $contexts($d->ben));
        writer::reset();
        provider::export_user_data(new approved_contextlist($d->learner, 'report_evidencereporter', [$context->id]));
        $data = writer::with_context($context)->get_data([get_string('appeals', 'report_evidencereporter')]);
        $this->assertSame('Ruby says question 4 was right.', $data->yourappeals[0]->grounds);

        provider::delete_data_for_user(new approved_contextlist($d->ben, 'report_evidencereporter', [$context->id]));
        $appeal = appeals::get((int) $appeal->id);
        $this->assertEquals(0, $appeal->reviewerid);
        $this->assertEquals(0, $appeal->decidedby);
        provider::delete_data_for_user(new approved_contextlist($d->learner, 'report_evidencereporter', [$context->id]));
        $this->assertFalse($DB->record_exists(appeals::TABLE, ['userid' => $d->learner->id]));
    }
}
