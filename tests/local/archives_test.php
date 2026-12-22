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

#[\PHPUnit\Framework\Attributes\CoversClass(archives::class)]
/**
 * Tests for course archives: making one, what's in it, downloading, keeping, which courses are due, a course deleted
 * with or without one, and removing a learner.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\archives
 */
final class archives_test extends \advanced_testcase {
    /**
     * A course that ended, delivering one unit with an assessment, and two learners (one whose enrolment ended).
     *
     * @return \stdClass
     */
    private function setup_data(): \stdClass {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'core_competency');
        set_config('archivefrom', 0, 'report_evidencereporter');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $d = new \stdClass();
        $d->course = $gen->create_course(['fullname' => 'CHCCCS007 T1 2027', 'shortname' => 'CHCCCS007 T1',
            'startdate' => time() - 120 * DAYSECS, 'enddate' => time() - 40 * DAYSECS]);
        $fw = $cgen->create_framework();
        $unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'CHCCCS007']);
        $pc = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'parentid' => $unit->get('id')]);
        $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $pc->get('id')]);
        $assign = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Task A']);
        $cgen->create_course_module_competency(['cmid' => $assign->cmid, 'competencyid' => $pc->get('id')]);
        $d->finn = $gen->create_and_enrol($d->course, 'student', ['firstname' => 'Finn', 'lastname' => 'Fletcher']);
        $d->ruby = $gen->create_user(['firstname' => 'Ruby', 'lastname' => 'Reyes']);
        $gen->enrol_user($d->ruby->id, $d->course->id, 'student', 'manual', time() - 100 * DAYSECS, time() - 50 * DAYSECS);
        $d->other = $gen->create_course(['startdate' => time() - 120 * DAYSECS, 'enddate' => time() - 40 * DAYSECS]);
        return $d;
    }

    /**
     * Making an archive: both learners (an ended enrolment too), one file each, kept 7 years; downloading it; it can't
     * be deleted before then.
     */
    public function test_build_and_download(): void {
        global $DB;
        $d = $this->setup_data();
        $id = archives::build((int) $d->course->id);
        $archive = archives::get($id);
        $this->assertSame('CHCCCS007 T1 2027', $archive->coursename);
        $this->assertSame(archives::MANUAL, $archive->reason);
        $this->assertEquals(2, $archive->learners);
        $this->assertGreaterThan(0, (int) $archive->size);
        $this->assertEqualsWithDelta(strtotime('+7 years', (int) $archive->timearchived), (int) $archive->keepuntil, 5);
        $users = archives::get_users($id);
        $userids = array_map(fn($u) => (int) $u->userid, array_values($users));
        $this->assertEqualsCanonicalizing([(int) $d->finn->id, (int) $d->ruby->id], $userids);
        $files = archives::files($id);
        $this->assertCount(2, $files);
        foreach ($users as $user) {
            $this->assertArrayHasKey($user->filename, $files);
        }

        [$path, $filename] = archives::download($id);
        $this->assertStringContainsString('CHCCCS007 T1', $filename);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        $this->assertContains('index.csv', $names);
        $this->assertContains('README.txt', $names);
        $this->assertCount(4, $names);
        $this->assertTrue($DB->record_exists(exports::TABLE, ['filename' => $filename]));

        try {
            archives::delete($id);
            $this->fail('Kept for 7 years');
        } catch (\moodle_exception $e) {
            $this->assertSame('archivekeep', $e->errorcode);
        }
        archives::delete($id, (int) $archive->keepuntil + 1);
        $this->assertNull(archives::get($id));
        $this->assertSame([], archives::files($id));
    }

    /**
     * Courses due: ended 30+ days ago with assessments linked to competencies, not yet archived, ended since archives
     * began, and only while automatic archives are on.
     */
    public function test_due_courses(): void {
        $d = $this->setup_data();
        $this->assertSame([(int) $d->course->id], archives::due_courses());
        set_config('archivedays', 60, 'report_evidencereporter');
        $this->assertSame([], archives::due_courses());
        set_config('archivedays', 30, 'report_evidencereporter');
        set_config('archivefrom', time() - 10 * DAYSECS, 'report_evidencereporter');
        $this->assertSame([], archives::due_courses(), 'Ended before automatic archives began');
        set_config('archivefrom', 0, 'report_evidencereporter');
        set_config('archiveauto', 0, 'report_evidencereporter');
        $this->assertSame([], archives::due_courses());
        set_config('archiveauto', 1, 'report_evidencereporter');

        $this->assertSame(1, archives::queue_due());
        $this->assertTrue(archives::pending((int) $d->course->id));
        $this->assertSame(0, archives::queue_due(), 'Already queued');
        $this->runAdhocTasks(\report_evidencereporter\task\archive_course::class);
        $archives = archives::get_all((int) $d->course->id);
        $this->assertCount(1, $archives);
        $this->assertSame(archives::AUTO, reset($archives)->reason);
        $this->assertSame([], archives::due_courses());
    }

    /**
     * A course deleted with an archive: the archive stays, marked. Without one but with results: the compliance
     * managers are told.
     */
    public function test_course_deleted(): void {
        $d = $this->setup_data();
        $id = archives::build((int) $d->course->id);
        delete_course($d->course, false);
        $archive = archives::get($id);
        $this->assertGreaterThan(0, (int) $archive->coursedeleted);
        $this->assertCount(2, archives::files($id));

        $mia = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        assign_capability(validation::CAPABILITY, CAP_ALLOW, $role, \context_system::instance());
        role_assign($role, $mia->id, \context_system::instance());
        $sink = $this->redirectMessages();
        $this->assertFalse(archives::course_deleted((int) $d->other->id, 'Other course', false), 'No results: nothing to say');
        $this->assertTrue(archives::course_deleted((int) $d->other->id, 'Other course', true));
        $messages = $sink->get_messages();
        $sink->close();
        $this->assertCount(1, $messages);
        $this->assertEquals($mia->id, $messages[0]->useridto);
        $this->assertStringContainsString('Other course', $messages[0]->subject);
    }

    /**
     * Removing a learner (privacy): their file goes, the others stay.
     */
    public function test_remove_users(): void {
        $d = $this->setup_data();
        $id = archives::build((int) $d->course->id);
        $before = (int) archives::get($id)->size;
        archives::remove_users([(int) $d->ruby->id]);
        $archive = archives::get($id);
        $this->assertEquals(1, $archive->learners);
        $this->assertLessThan($before, (int) $archive->size);
        $this->assertCount(1, archives::files($id));
        $userids = array_map(fn($u) => (int) $u->userid, array_values(archives::get_users($id)));
        $this->assertSame([(int) $d->finn->id], $userids);
    }
}
