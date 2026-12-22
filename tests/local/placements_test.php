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

#[\PHPUnit\Framework\Attributes\CoversClass(placements::class)]
/**
 * Tests for work placements: hours, the supervisor's link and sign-off, verification, the record, privacy.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\placements
 */
final class placements_test extends \advanced_testcase {
    /**
     * A course with a learner, a trainer and a placement for the learner.
     *
     * @return \stdClass
     */
    private function setup_data(): \stdClass {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $d = new \stdClass();
        $d->course = $gen->create_course();
        $d->learner = $gen->create_and_enrol($d->course, 'student', ['firstname' => 'Ellie', 'lastname' => 'Learner']);
        $d->trainer = $gen->create_and_enrol($d->course, 'editingteacher');
        $this->setUser($d->trainer);
        $d->placementid = placements::save((object) [
            'courseid' => $d->course->id,
            'userid' => $d->learner->id,
            'workplace' => 'Sunshine Coast Community Care',
            'supervisorname' => 'Sam Supervisor',
            'supervisoremail' => 'Sam@Example.com',
            'supervisorrole' => 'Team leader',
            'startdate' => mktime(0, 0, 0, 2, 2, 2027),
            'enddate' => mktime(0, 0, 0, 6, 30, 2027),
            'minutesrequired' => 400 * 60,
        ]);
        return $d;
    }

    /**
     * Hours typed in the usual ways are read; nonsense and out-of-range values aren't. Minutes show as hours.
     */
    public function test_hours(): void {
        $this->assertSame(450, placements::parse_hours('7.5'));
        $this->assertSame(450, placements::parse_hours('7,5'));
        $this->assertSame(450, placements::parse_hours('7:30'));
        $this->assertSame(450, placements::parse_hours('7h30'));
        $this->assertSame(420, placements::parse_hours('7h'));
        $this->assertSame(480, placements::parse_hours(' 8 '));
        $this->assertSame(15, placements::parse_hours('0.25'));
        $this->assertNull(placements::parse_hours('0'));
        $this->assertNull(placements::parse_hours('25'));
        $this->assertNull(placements::parse_hours('7:75'));
        $this->assertNull(placements::parse_hours('seven'));
        $this->assertNull(placements::parse_hours(''));
        $this->assertSame('7.5', placements::hours(450));
        $this->assertSame('8', placements::hours(480));
        $this->assertSame('7.25', placements::hours(435));
        $this->assertSame('0', placements::hours(0));
    }

    /**
     * Who may manage, see and log: staff manage everything; the learner sees and logs their own; another learner
     * neither.
     */
    public function test_access(): void {
        $d = $this->setup_data();
        $placement = placements::get($d->placementid);
        $this->assertSame('sam@example.com', $placement->supervisoremail, 'Email kept in lower case');
        $this->assertTrue(placements::can_manage((int) $d->course->id));
        $this->assertTrue(placements::can_log($placement));
        $this->setUser($d->learner);
        $this->assertFalse(placements::can_manage((int) $d->course->id));
        $this->assertTrue(placements::can_view($placement));
        $this->assertTrue(placements::can_log($placement));
        $other = $this->getDataGenerator()->create_and_enrol($d->course, 'student');
        $this->setUser($other);
        $this->assertFalse(placements::can_view($placement));
        $this->assertFalse(placements::can_log($placement));
    }

    /**
     * Logging hours, totals, and the supervisor's link: made, found by its token only while it works, replaced by a new
     * one, stopped, and stopped when the supervisor's address changes.
     */
    public function test_entries_and_links(): void {
        $d = $this->setup_data();
        $this->setUser($d->learner);
        $e1 = placements::add_entry($d->placementid, mktime(0, 0, 0, 2, 3, 2027), 450, 'Client intake');
        placements::add_entry($d->placementid, mktime(0, 0, 0, 2, 4, 2027), 480, 'Case notes');
        $placement = placements::get($d->placementid);
        $totals = placements::totals($placement);
        $this->assertSame(930, $totals->logged);
        $this->assertSame(930, $totals->waiting);
        $this->assertSame(0, $totals->confirmed);
        $this->assertSame(0, $totals->percent);
        placements::update_entry($e1, mktime(0, 0, 0, 2, 3, 2027), 420, 'Client intake and handover');
        $this->assertSame(900, placements::totals($placement)->logged);

        $this->setUser($d->trainer);
        $this->assertFalse(placements::link_active($placement));
        $url = placements::make_link($placement, 'copied');
        $token = $url->get_param('t');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $token);
        $placement = placements::get($d->placementid);
        $this->assertNotSame($token, $placement->tokenhash, 'Only a hash is kept');
        $this->assertSame('copied', $placement->tokenhow);
        $this->assertEquals($d->placementid, placements::from_token($token)->id);
        $this->assertNull(placements::from_token('nonsense'));
        $this->assertNull(placements::from_token(str_repeat('a', 48)));
        $this->assertNull(placements::from_token($token, time() + 31 * DAYSECS), 'Expired after 30 days');

        // A new link stops the old one.
        $token2 = placements::make_link($placement, 'copied')->get_param('t');
        $this->assertNull(placements::from_token($token));
        $this->assertNotNull(placements::from_token($token2));
        placements::revoke_link($d->placementid);
        $this->assertNull(placements::from_token($token2));

        // A new supervisor address stops the link.
        $token3 = placements::make_link($placement, 'copied')->get_param('t');
        $data = placements::get($d->placementid);
        $data->supervisoremail = 'pat@example.com';
        placements::save($data);
        $this->assertNull(placements::from_token($token3));
        // Other changes keep it.
        $token4 = placements::make_link(placements::get($d->placementid), 'copied')->get_param('t');
        $data = placements::get($d->placementid);
        $data->workplace = 'Sunshine Coast Community Care (Nambour)';
        placements::save($data);
        $this->assertNotNull(placements::from_token($token4));
    }

    /**
     * Emailing the link: one email to the supervisor, with the learner, the workplace and a link that works.
     */
    public function test_send_link(): void {
        $d = $this->setup_data();
        placements::add_entry($d->placementid, time(), 450, 'Client intake');
        $sink = $this->redirectEmails();
        $this->assertTrue(placements::send_link(placements::get($d->placementid)));
        $emails = $sink->get_messages();
        $sink->close();
        $this->assertCount(1, $emails);
        $this->assertSame('sam@example.com', $emails[0]->to);
        $this->assertStringContainsString('Ellie Learner', $emails[0]->subject);
        $body = quoted_printable_decode($emails[0]->body);
        $this->assertStringContainsString('Sunshine Coast Community Care', $body);
        $this->assertMatchesRegularExpression('~supervisor\.php\?t=([0-9a-f]{48})~', $body);
        preg_match('~supervisor\.php\?t=([0-9a-f]{48})~', $body, $m);
        $this->assertEquals($d->placementid, placements::from_token($m[1])->id);
        $this->assertSame('email', placements::get($d->placementid)->tokenhow);
    }

    /**
     * The supervisor signs: hours confirmed (one corrected), one queried with a comment, a report; confirmed entries
     * lock; the queried one goes back to the learner and returns to waiting when fixed; the fingerprint holds until
     * something signed changes.
     */
    public function test_sign(): void {
        $d = $this->setup_data();
        $this->setUser($d->learner);
        $e1 = placements::add_entry($d->placementid, mktime(0, 0, 0, 2, 3, 2027), 450, 'Client intake');
        $e2 = placements::add_entry($d->placementid, mktime(0, 0, 0, 2, 4, 2027), 480, 'Case notes');
        $e3 = placements::add_entry($d->placementid, mktime(0, 0, 0, 2, 5, 2027), 480, 'Team meeting');
        $this->setUser(0);
        $placement = placements::get($d->placementid);

        // A query needs a comment.
        try {
            placements::sign($placement, [$e3 => ['status' => placements::QUERIED, 'comment' => '']], 'Sam Supervisor');
            $this->fail('Query without a comment');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('comment', $e->getMessage());
        }
        // A name is needed.
        try {
            placements::sign($placement, [$e1 => ['status' => placements::CONFIRMED, 'minutes' => 450]], ' ');
            $this->fail('No name');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('name', $e->getMessage());
        }

        $signoffid = placements::sign($placement, [
            $e1 => ['status' => placements::CONFIRMED, 'minutes' => 450],
            $e2 => ['status' => placements::CONFIRMED, 'minutes' => 420, 'comment' => 'Left at 3'],
            $e3 => ['status' => placements::QUERIED, 'comment' => 'Not rostered that day'],
        ], 'Sam Supervisor', 'Ellie is reliable and good with clients.', '203.0.113.5', 'Test browser');
        $entries = placements::entries($d->placementid);
        $this->assertEquals(placements::CONFIRMED, $entries[$e1]->status);
        $this->assertEquals(420, $entries[$e2]->confirmedminutes);
        $this->assertEquals(placements::QUERIED, $entries[$e3]->status);
        $this->assertEquals($signoffid, $entries[$e1]->signoffid);
        $totals = placements::totals($placement, $entries);
        $this->assertSame(870, $totals->confirmed);
        $this->assertSame(480, $totals->queried);
        $this->assertSame(0, $totals->waiting);
        $this->assertSame(3, $totals->percent);
        $this->assertSame('8 → 7', placements::entry_hours($entries[$e2]));

        $signoff = placements::signoffs($d->placementid)[$signoffid];
        $this->assertSame('203.0.113.5', $signoff->ip);
        $this->assertSame('sam@example.com', $signoff->supervisoremail);
        $this->assertEquals(3, $signoff->entries);
        $this->assertEquals(870, $signoff->confirmedminutes);
        $this->assertTrue(placements::signoff_intact($placement, $signoff));

        // Signing again ignores what's already decided.
        try {
            placements::sign($placement, [$e1 => ['status' => placements::QUERIED, 'comment' => 'x']], 'Sam Supervisor');
            $this->fail('Nothing new to sign');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('Nothing', $e->getMessage());
        }

        // Confirmed hours are locked; queried ones go back to waiting when fixed.
        $this->setUser($d->learner);
        try {
            placements::update_entry($e1, time(), 60, 'Changed');
            $this->fail('Confirmed entries are locked');
        } catch (\moodle_exception $e) {
            $this->assertSame('plcentrylocked', $e->errorcode);
        }
        try {
            placements::delete_entry($e2);
            $this->fail('Confirmed entries are locked');
        } catch (\moodle_exception $e) {
            $this->assertSame('plcentrylocked', $e->errorcode);
        }
        placements::update_entry($e3, mktime(0, 0, 0, 2, 6, 2027), 480, 'Team meeting (moved to Saturday)');
        $this->assertEquals(placements::WAITING, placements::entries($d->placementid)[$e3]->status);

        // Changing what was signed behind the plugin's back shows.
        global $DB;
        $DB->set_field(placements::ENTRIES, 'confirmedminutes', 600, ['id' => $e2]);
        $this->assertFalse(placements::signoff_intact($placement, $signoff));
    }

    /**
     * The record for evidence packs: details, entries, the sign-off with its report and declaration, verification;
     * the supervisor's name and email hidden with staff names.
     */
    public function test_record_html(): void {
        $d = $this->setup_data();
        $e1 = placements::add_entry($d->placementid, mktime(0, 0, 0, 2, 3, 2027), 450, 'Client intake with Ellie');
        $placement = placements::get($d->placementid);
        placements::sign(
            $placement,
            [$e1 => ['status' => placements::CONFIRMED, 'minutes' => 450]],
            'Sam Supervisor',
            'Good work.'
        );
        placements::verify($d->placementid, 'Phoned the workplace on 10 Feb');
        $placement = placements::get($d->placementid);
        $html = placements::record_html($placement);
        $expected = ['Sunshine Coast Community Care', 'Sam Supervisor', 'sam@example.com', 'Client intake', 'Good work.',
            'Phoned the workplace', '7.5', get_string('plcintact', 'report_evidencereporter')];
        foreach ($expected as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $identity = identity::from_flags(\core_user::get_user($d->learner->id), ['redactname' => 1, 'redactstaff' => 1]);
        $html = placements::record_html($placement, $identity);
        $this->assertStringNotContainsString('Sam Supervisor', $html);
        $this->assertStringNotContainsString('sam@example.com', $html);
        $this->assertStringNotContainsString('Ellie', $html);
    }

    /**
     * Privacy: the learner's placements export and delete; staff who worked on them are anonymised; deleting the
     * course deletes its placements.
     */
    public function test_privacy(): void {
        global $DB;
        $d = $this->setup_data();
        $e1 = placements::add_entry($d->placementid, time(), 450, 'Client intake');
        placements::verify($d->placementid, 'Phoned');
        $context = \context_course::instance($d->course->id);

        $contexts = fn($user) => array_map('intval', provider::get_contexts_for_userid((int) $user->id)->get_contextids());
        $this->assertContains((int) $context->id, $contexts($d->learner));
        $this->assertContains((int) $context->id, $contexts($d->trainer));
        $userlist = new \core_privacy\local\request\userlist($context, 'report_evidencereporter');
        provider::get_users_in_context($userlist);
        $userids = array_map('intval', $userlist->get_userids());
        $this->assertContains((int) $d->learner->id, $userids);
        $this->assertContains((int) $d->trainer->id, $userids);

        writer::reset();
        provider::export_user_data(new approved_contextlist($d->learner, 'report_evidencereporter', [$context->id]));
        $data = writer::with_context($context)->get_data([get_string('plctitle', 'report_evidencereporter')]);
        $this->assertSame('Sunshine Coast Community Care', $data->yourplacements[0]->workplace);
        $this->assertSame('Client intake', $data->yourplacements[0]->entries[0]->activities);

        // The trainer goes: anonymised, the placement stays.
        provider::delete_data_for_user(new approved_contextlist($d->trainer, 'report_evidencereporter', [$context->id]));
        $placement = placements::get($d->placementid);
        $this->assertNotNull($placement);
        $this->assertEquals(0, $placement->createdby);
        $this->assertEquals(0, $placement->verifiedby);
        $this->assertEquals(0, $DB->get_field(placements::ENTRIES, 'enteredby', ['id' => $e1]));

        // The learner goes: their placement goes with its entries.
        provider::delete_data_for_user(new approved_contextlist($d->learner, 'report_evidencereporter', [$context->id]));
        $this->assertNull(placements::get($d->placementid));
        $this->assertFalse($DB->record_exists(placements::ENTRIES, ['placementid' => $d->placementid]));

        // Deleting the course deletes its placements.
        $this->setAdminUser();
        $id = placements::save((object) ['courseid' => $d->course->id, 'userid' => $d->learner->id, 'workplace' => 'W',
            'supervisorname' => 'S', 'supervisoremail' => 's@example.com']);
        delete_course($d->course, false);
        $this->assertNull(placements::get($id));
    }
}
