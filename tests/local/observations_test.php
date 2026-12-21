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

/**
 * Tests for observation sessions on checklists.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\observations
 */
final class observations_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        checklist_items::reset_cache();
        if (!checklist_items::is_installed()) {
            $this->markTestSkipped('The Checklist activity (mod_checklist) is not installed.');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * A course with a teacher-marked checklist (a heading and three items) and a group of two learners.
     *
     * @return \stdClass
     */
    private function setup_data(): \stdClass {
        global $DB;
        $gen = $this->getDataGenerator();
        $d = new \stdClass();
        $d->course = $gen->create_course(['shortname' => 'CHCCCS019']);
        $d->wade = $gen->create_user(['firstname' => 'Wade', 'lastname' => 'Adams']);
        $d->zoe = $gen->create_user(['firstname' => 'Zoe', 'lastname' => 'Brown']);
        $d->other = $gen->create_user(['firstname' => 'Otto', 'lastname' => 'Other']);
        foreach ([$d->wade, $d->zoe, $d->other] as $user) {
            $gen->enrol_user($user->id, $d->course->id, 'student');
        }
        $d->group = $gen->create_group(['courseid' => $d->course->id, 'name' => 'Group A']);
        $gen->create_group_member(['groupid' => $d->group->id, 'userid' => $d->wade->id]);
        $gen->create_group_member(['groupid' => $d->group->id, 'userid' => $d->zoe->id]);
        $checklist = $gen->create_module('checklist', ['course' => $d->course->id, 'name' => 'Observation: crisis response',
            'teacheredit' => 1, 'teachercomments' => 1]);
        $d->checklistid = (int) $checklist->id;
        $d->cm = get_fast_modinfo($d->course)->get_cm($checklist->cmid);
        $d->items = [];
        $position = 1;
        foreach (
            [['Respond to the crisis', 2], ['Recognises signs', 0], ['Asks directly about safety', 0],
                ['Seeks advice', 0]] as [$text, $type]
        ) {
            $d->items[$text] = (int) $DB->insert_record('checklist_item', ['checklist' => $checklist->id, 'userid' => 0,
                'displaytext' => $text, 'position' => $position++, 'itemoptional' => $type]);
        }
        return $d;
    }

    /**
     * The checklist's own teacher mark.
     *
     * @param int $userid
     * @param int $itemid
     * @return int
     */
    private function checklist_mark(int $userid, int $itemid): int {
        global $DB;
        return (int) $DB->get_field('checklist_check', 'teachermark', ['userid' => $userid, 'item' => $itemid]);
    }

    /**
     * A group session lists the group's learners; tapping writes the checklist's own mark, cycling Yes, No and back.
     */
    public function test_group_session_marks_checklist(): void {
        $d = $this->setup_data();
        $this->assertTrue(observations::available($d->cm));
        $this->assertTrue(observations::can_observe($d->cm));
        $id = observations::create_session($d->cm, (int) $d->group->id, 0, time(), 'Simulated workplace', 0);
        $session = observations::get_session($id);
        $learners = observations::learners($id);
        $this->assertSame([(int) $d->wade->id, (int) $d->zoe->id], array_keys($learners));
        $this->assertSame('Group A', observations::session_who($session));

        $item = $d->items['Recognises signs'];
        $cell = observations::set_mark($session, (int) $d->wade->id, $item, checklist_items::MARK_YES);
        $this->assertSame(checklist_items::MARK_YES, $cell->mark);
        $this->assertSame(checklist_items::MARK_YES, $cell->checklist);
        $this->assertSame(checklist_items::MARK_YES, $this->checklist_mark((int) $d->wade->id, $item));

        observations::set_mark($session, (int) $d->wade->id, $item, checklist_items::MARK_NO);
        $this->assertSame(checklist_items::MARK_NO, $this->checklist_mark((int) $d->wade->id, $item));
        observations::set_mark($session, (int) $d->wade->id, $item, checklist_items::MARK_UNDECIDED);
        $this->assertSame(checklist_items::MARK_UNDECIDED, $this->checklist_mark((int) $d->wade->id, $item));

        // A heading can't be marked, and someone outside the session can't be either.
        observations::set_mark($session, (int) $d->wade->id, $d->items['Respond to the crisis'], checklist_items::MARK_YES);
        $this->assertSame(0, $this->checklist_mark((int) $d->wade->id, $d->items['Respond to the crisis']));
        $this->expectException(\moodle_exception::class);
        observations::set_mark($session, (int) $d->other->id, $item, checklist_items::MARK_YES);
    }

    /**
     * An item seen on one occasion stays Yes on the checklist when a later occasion marks it No; both occasions are
     * kept, in date order. A mark made in the checklist itself before a session isn't wiped by clearing in the session.
     */
    public function test_later_no_keeps_earlier_yes(): void {
        global $DB;
        $d = $this->setup_data();
        $item = $d->items['Asks directly about safety'];
        $first = observations::get_session(observations::create_session(
            $d->cm,
            0,
            (int) $d->wade->id,
            strtotime('2026-12-01'),
            'Workplace',
            0
        ));
        observations::set_mark($first, (int) $d->wade->id, $item, checklist_items::MARK_YES);
        observations::finish($first);
        $second = observations::get_session(observations::create_session(
            $d->cm,
            0,
            (int) $d->wade->id,
            strtotime('2026-12-15'),
            'Simulated workplace',
            0
        ));
        observations::set_mark($second, (int) $d->wade->id, $item, checklist_items::MARK_NO);
        $this->assertSame(checklist_items::MARK_YES, $this->checklist_mark((int) $d->wade->id, $item));

        $occasions = observations::occasions((int) $d->cm->id, (int) $d->wade->id);
        $this->assertCount(2, $occasions);
        $this->assertSame(['2. Asks directly about safety'], $occasions[0]->yes);
        $this->assertSame(['2. Asks directly about safety'], $occasions[1]->no);
        $this->assertTrue($occasions[0]->finished);
        $this->assertFalse($occasions[1]->finished);

        // Marked No in the checklist itself, then Yes and cleared in a session: back to No.
        $seeks = $d->items['Seeks advice'];
        $DB->insert_record('checklist_check', ['item' => $seeks, 'userid' => $d->zoe->id, 'usertimestamp' => 0,
            'teachermark' => checklist_items::MARK_NO, 'teachertimestamp' => time(), 'teacherid' => 2]);
        $third = observations::get_session(observations::create_session($d->cm, (int) $d->group->id, 0, time(), '', 0));
        observations::set_mark($third, (int) $d->zoe->id, $seeks, checklist_items::MARK_YES);
        $this->assertSame(checklist_items::MARK_YES, $this->checklist_mark((int) $d->zoe->id, $seeks));
        observations::set_mark($third, (int) $d->zoe->id, $seeks, checklist_items::MARK_UNDECIDED);
        $this->assertSame(checklist_items::MARK_NO, $this->checklist_mark((int) $d->zoe->id, $seeks));
    }

    /**
     * Tapping an item marks it Yes for everyone present and skips the absent; tapping again clears it. Tapping a learner
     * marks all their items. An absent learner can't be marked, and a learner with marks can't be marked absent.
     */
    public function test_bulk_marking_and_absence(): void {
        $d = $this->setup_data();
        $session = observations::get_session(observations::create_session($d->cm, (int) $d->group->id, 0, time(), '', 0));
        $item = $d->items['Recognises signs'];
        observations::set_absent($session, (int) $d->zoe->id, true);
        observations::toggle_item($session, $item);
        $this->assertSame(checklist_items::MARK_YES, $this->checklist_mark((int) $d->wade->id, $item));
        $this->assertSame(0, $this->checklist_mark((int) $d->zoe->id, $item));
        observations::toggle_item($session, $item);
        $this->assertSame(0, $this->checklist_mark((int) $d->wade->id, $item));

        observations::toggle_learner($session, (int) $d->wade->id);
        foreach (['Recognises signs', 'Asks directly about safety', 'Seeks advice'] as $text) {
            $this->assertSame(checklist_items::MARK_YES, $this->checklist_mark((int) $d->wade->id, $d->items[$text]));
        }
        $this->assertCount(6, observations::cells($session));

        try {
            observations::set_mark($session, (int) $d->zoe->id, $item, checklist_items::MARK_YES);
            $this->fail('An absent learner was marked.');
        } catch (\moodle_exception $e) {
            $this->assertSame('obsisabsent', $e->errorcode);
        }
        $this->expectException(\moodle_exception::class);
        observations::set_absent($session, (int) $d->wade->id, true);
    }

    /**
     * Item comments go to the checklist too; the overall comment stays with the occasion; both are in the occasions
     * record. A finished session can't be changed until it's reopened; an empty one can be discarded.
     */
    public function test_comments_finish_and_reopen(): void {
        global $DB;
        $d = $this->setup_data();
        $session = observations::get_session(observations::create_session(
            $d->cm,
            0,
            (int) $d->wade->id,
            time(),
            'Workplace',
            0
        ));
        $item = $d->items['Seeks advice'];
        observations::set_comment($session, (int) $d->wade->id, $item, 'Called the supervisor straight away.');
        $this->assertSame('Called the supervisor straight away.', $DB->get_field(
            'checklist_comment',
            'text',
            ['itemid' => $item, 'userid' => $d->wade->id]
        ));
        observations::set_overall($session, (int) $d->wade->id, 'Calm and confident throughout.');
        $this->assertSame('Calm and confident throughout.', observations::learners((int) $session->id)[$d->wade->id]->comment);
        $html = observations::occasions_html((int) $d->cm->id, (int) $d->wade->id, true);
        $this->assertStringContainsString('Calm and confident throughout.', $html);
        $this->assertStringContainsString('Called the supervisor straight away.', $html);
        $this->assertStringContainsString('Workplace', $html);

        // Clearing the comment takes back what this session put on the checklist.
        observations::set_comment($session, (int) $d->wade->id, $item, '');
        $this->assertFalse($DB->record_exists('checklist_comment', ['itemid' => $item, 'userid' => $d->wade->id]));

        observations::finish(observations::get_session((int) $session->id));
        $session = observations::get_session((int) $session->id);
        $this->assertSame(observations::STATUS_FINISHED, (int) $session->status);
        try {
            observations::set_mark($session, (int) $d->wade->id, $item, checklist_items::MARK_YES);
            $this->fail('A finished session was changed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('obsfinishedalready', $e->errorcode);
        }
        observations::reopen($session);
        $session = observations::get_session((int) $session->id);
        observations::set_mark($session, (int) $d->wade->id, $item, checklist_items::MARK_YES);
        $this->assertFalse(observations::discard($session));

        $empty = observations::get_session(observations::create_session($d->cm, (int) $d->group->id, 0, time(), '', 0));
        $this->assertTrue(observations::discard($empty));
        $this->assertFalse($DB->record_exists(observations::TABLE, ['id' => $empty->id]));
    }

    /**
     * Progress and counts: a learner with every item Yes is complete; one started but not finished is counted, and
     * turns red once they haven't been observed for longer than the marking threshold.
     */
    public function test_progress_and_counts(): void {
        $d = $this->setup_data();
        $old = observations::get_session(observations::create_session(
            $d->cm,
            0,
            (int) $d->zoe->id,
            time() - 30 * DAYSECS,
            '',
            0
        ));
        observations::set_mark($old, (int) $d->zoe->id, $d->items['Recognises signs'], checklist_items::MARK_YES);
        $session = observations::get_session(observations::create_session($d->cm, 0, (int) $d->wade->id, time(), '', 0));
        observations::toggle_learner($session, (int) $d->wade->id);

        $userids = [(int) $d->wade->id, (int) $d->zoe->id, (int) $d->other->id];
        $progress = observations::progress((int) $d->course->id, $userids)[(int) $d->cm->id];
        $this->assertSame(3, $progress->total);
        $this->assertSame(1, $progress->complete);
        $this->assertSame([(int) $d->zoe->id], array_keys($progress->started));

        $counts = observations::counts((int) $d->course->id, $userids);
        $this->assertSame(1, $counts->observe);
        $this->assertSame(1, $counts->observered);
        $this->assertSame(1, marking::build((int) $d->course->id)->counts->observe);

        $summary = observations::course_summary((int) $d->course->id);
        $this->assertCount(1, $summary);
        $this->assertSame(1, $summary[0]['complete']);
        $this->assertCount(2, $summary[0]['open']);

        observations::delete_for_activity((int) $d->cm->id);
        $this->assertSame([], observations::sessions((int) $d->cm->id));
    }

    /**
     * Privacy: the learner's marks and comments go; the observer is anonymised.
     */
    public function test_privacy_delete(): void {
        global $DB;
        $d = $this->setup_data();
        $observer = $this->getDataGenerator()->create_user();
        $session = observations::get_session(observations::create_session(
            $d->cm,
            (int) $d->group->id,
            0,
            time(),
            '',
            (int) $observer->id
        ));
        observations::set_mark($session, (int) $d->wade->id, $d->items['Recognises signs'], checklist_items::MARK_YES);
        observations::set_overall($session, (int) $d->wade->id, 'Good work.');
        $context = \context_module::instance($d->cm->id);
        $contexts = \report_evidencereporter\privacy\provider::get_contexts_for_userid((int) $d->wade->id)->get_contextids();
        $this->assertContains($context->id, array_map('intval', $contexts));

        $userlist = new \core_privacy\local\request\userlist($context, 'report_evidencereporter');
        \report_evidencereporter\privacy\provider::get_users_in_context($userlist);
        $this->assertContains((int) $observer->id, $userlist->get_userids());

        $approved = new \core_privacy\local\request\approved_userlist(
            $context,
            'report_evidencereporter',
            [(int) $d->wade->id, (int) $observer->id]
        );
        \report_evidencereporter\privacy\provider::delete_data_for_users($approved);
        $this->assertFalse($DB->record_exists(observations::MARKS, ['userid' => $d->wade->id]));
        $this->assertFalse($DB->record_exists(observations::LEARNERS, ['userid' => $d->wade->id]));
        $this->assertSame(0, (int) $DB->get_field(observations::TABLE, 'observerid', ['id' => $session->id]));
        $this->assertTrue($DB->record_exists(observations::LEARNERS, ['userid' => $d->zoe->id]));
    }

    /**
     * The web services the Moodle app uses: start a session, then tap, comment, mark absent and finish; and the app's
     * course tab and session screens render (one item at a time, and one learner with overall comments).
     */
    public function test_web_services_and_app_screens(): void {
        $d = $this->setup_data();
        $start = \report_evidencereporter\external\observe_start::execute(
            (int) $d->cm->id,
            (int) $d->group->id,
            0,
            '2026-12-22',
            'Simulated workplace'
        );
        $sessionid = $start['sessionid'];
        $session = observations::get_session($sessionid);
        $this->assertSame('Simulated workplace', $session->setting);
        $this->assertSame('2026-12-22', date('Y-m-d', (int) $session->observedate));

        $item = $d->items['Recognises signs'];
        $update = fn($action, $userid = 0, $itemid = 0, $mark = 0, $text = '') =>
            \report_evidencereporter\external\observe_update::execute($sessionid, $action, $userid, $itemid, $mark, $text);
        $result = json_decode($update('cell', (int) $d->wade->id, $item)['result']);
        $this->assertSame(checklist_items::MARK_YES, $result->cells[0]->mark);
        $update('cell', (int) $d->wade->id, $item);
        $this->assertSame(checklist_items::MARK_NO, $this->checklist_mark((int) $d->wade->id, $item));
        $update('absent', (int) $d->zoe->id, 0, 1);
        $update('comment', (int) $d->wade->id, $item, 0, 'Missed the cue.');
        $update('overall', (int) $d->wade->id, 0, 0, 'Good rapport.');
        $this->assertSame('Good rapport.', observations::learners($sessionid)[$d->wade->id]->comment);

        $course = \report_evidencereporter\output\mobile::mobile_course_view(['courseid' => $d->course->id]);
        $this->assertStringContainsString('Observation: crisis response', $course['templates'][0]['html']);
        $this->assertStringContainsString('report_evidencereporter_observe_start', $course['templates'][0]['html']);
        $this->assertArrayHasKey('g' . $d->cm->id, $course['otherdata']);
        $init = \report_evidencereporter\output\mobile::mobile_init([]);
        $this->assertIsArray($init['restrict']['courses']);

        $view = \report_evidencereporter\output\mobile::mobile_session_view(['sessionid' => $sessionid, 'itemid' => $item]);
        $html = $view['templates'][0]['html'];
        $this->assertStringContainsString('Recognises signs', $html);
        $this->assertStringContainsString('Wade Adams', $html);
        $this->assertSame('Missed the cue.', $view['otherdata']['c' . $d->wade->id . '_' . $item]);
        $view = \report_evidencereporter\output\mobile::mobile_session_view(['sessionid' => $sessionid,
            'userid' => (int) $d->wade->id]);
        $this->assertSame('Good rapport.', $view['otherdata']['o' . $d->wade->id]);

        try {
            $update('finish');
            $this->fail('Finished without the declaration.');
        } catch (\moodle_exception $e) {
            $this->assertSame('obsdeclarerequired', $e->errorcode);
        }
        $update('finish', 0, 0, 1);
        $this->assertSame(observations::STATUS_FINISHED, (int) observations::get_session($sessionid)->status);
    }
}
