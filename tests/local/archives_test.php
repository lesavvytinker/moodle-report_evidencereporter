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

        $this->assertSame(archives::COMPLETE, $archive->status);
        $parts = archives::build_download($id);
        $this->assertCount(1, $parts);
        $filename = $parts[0]->get_filename();
        $this->assertStringContainsString('CHCCCS007 T1', $filename);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($parts[0]->copy_content_to_temp()));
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
        ob_start();
        $this->runAdhocTasks(\report_evidencereporter\task\archive_course::class);
        ob_end_clean();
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
     * An archive stopped partway: it's not complete, the course still counts as not archived if it's deleted, and the
     * next try carries on, leaving learners already in it alone and trying the one it stopped on last.
     */
    public function test_carries_on(): void {
        global $DB;
        $d = $this->setup_data();
        $id = archives::build((int) $d->course->id, archives::AUTO);
        $ruby = $DB->get_record(archives::USERS, ['archiveid' => $id, 'userid' => $d->ruby->id]);
        $finn = $DB->get_record(archives::USERS, ['archiveid' => $id, 'userid' => $d->finn->id]);
        $rubyfile = (int) archives::files($id)[$ruby->filename]->get_id();

        // As if the server stopped while Finn's packs were being made.
        archives::files($id)[$finn->filename]->delete();
        $DB->update_record(archives::USERS, (object) ['id' => $finn->id, 'filename' => '', 'failed' => 1]);
        $DB->update_record(archives::TABLE, (object) ['id' => $id, 'status' => archives::BUILDING, 'learners' => 1,
            'timecompleted' => 0]);
        $this->assertFalse(archives::queue_download($id, (int) get_admin()->id), 'Not while it is being made');
        $this->assertTrue(archives::can_retry(archives::get($id)));
        $this->assertSame([], archives::due_courses(), 'Carried on with, not started again');
        $this->assertSame(1, archives::resume_unfinished());
        $this->assertSame(0, archives::resume_unfinished(), 'Already queued');
        $this->assertSame(0, archives::queue((int) $d->course->id, (int) get_admin()->id), 'Already being made');
        ob_start();
        $this->runAdhocTasks(\report_evidencereporter\task\archive_course::class);
        ob_end_clean();

        $this->assertCount(1, archives::get_all((int) $d->course->id), 'The same archive');
        $archive = archives::get($id);
        $this->assertSame(archives::COMPLETE, $archive->status);
        $this->assertEquals([2, 2, 2], [$archive->learners, $archive->total, $archive->attempts]);
        $files = archives::files($id);
        $this->assertCount(2, $files);
        $this->assertSame($rubyfile, (int) $files[$ruby->filename]->get_id(), 'Ruby was already in it');
        $this->assertEquals(array_sum(array_map(fn($f) => $f->get_filesize(), $files)), $archive->size);
    }

    /**
     * After enough tries an unfinished archive is left incomplete and the compliance managers are told, once; trying again
     * by hand starts the count again and tells whoever asked. A course deleted with only that is reported.
     */
    public function test_incomplete(): void {
        global $DB;
        $d = $this->setup_data();
        $mia = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        assign_capability(validation::CAPABILITY, CAP_ALLOW, $role, \context_system::instance());
        role_assign($role, $mia->id, \context_system::instance());
        $sink = $this->redirectMessages();
        $id = archives::build((int) $d->course->id, archives::AUTO);
        $this->assertCount(0, $sink->get_messages(), 'Nothing to say about an automatic archive that worked');
        $DB->set_field(archives::USERS, 'failed', 1, ['archiveid' => $id, 'userid' => $d->finn->id]);
        $DB->update_record(archives::TABLE, (object) ['id' => $id, 'status' => archives::BUILDING,
            'attempts' => archives::MAX_ATTEMPTS]);
        $this->assertSame(0, archives::resume_unfinished());
        $this->assertSame(archives::INCOMPLETE, archives::get($id)->status);
        $this->assertSame(0, archives::resume_unfinished());
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($mia->id, $messages[0]->useridto);
        $this->assertStringContainsString('incomplete', $messages[0]->subject);

        // An incomplete archive can be downloaded, and says so.
        $parts = archives::build_download($id);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($parts[0]->copy_content_to_temp()));
        $this->assertStringContainsString('incomplete', $zip->getFromName('README.txt'));
        $zip->close();

        $sink->clear();
        $this->assertTrue(archives::retry($id, (int) get_admin()->id));
        ob_start();
        $this->runAdhocTasks(\report_evidencereporter\task\archive_course::class);
        ob_end_clean();
        $this->assertSame(archives::COMPLETE, archives::get($id)->status);
        $this->assertEqualsCanonicalizing(
            [(int) $mia->id, (int) get_admin()->id],
            array_map(fn($m) => (int) $m->useridto, $sink->get_messages())
        );
        $this->assertFalse(archives::retry($id, (int) get_admin()->id), 'Nothing left to do');

        // Deleted with only an unfinished archive: reported.
        $sink->clear();
        $DB->set_field(archives::TABLE, 'status', archives::BUILDING, ['id' => $id]);
        $this->assertTrue(archives::course_deleted((int) $d->course->id, 'CHCCCS007', true));
        $this->assertSame(archives::INCOMPLETE, archives::get($id)->status);
        $this->assertCount(1, $sink->get_messages());
        $sink->close();
    }

    /**
     * Parts by size: in order, never over the limit, except one learner bigger than it.
     */
    public function test_plan_parts(): void {
        $this->assertSame([['a', 'b'], ['c'], ['d', 'e']], archives::plan_parts(
            ['a' => 40, 'b' => 60, 'c' => 250, 'd' => 1, 'e' => 99],
            100
        ));
        $this->assertSame([[]], archives::plan_parts([], 100));
    }

    /**
     * A download too big for one file: made in the background in parts, each logged; whoever asked is told; a part made
     * before an interruption is kept; removed with the learner, and after a week.
     */
    public function test_download_in_parts(): void {
        global $DB, $USER;
        $d = $this->setup_data();
        $id = archives::build((int) $d->course->id);
        $admin = (int) $USER->id;
        // The setting is in MB, so make the files look big enough for two parts.
        set_config('archivepartsize', 1, 'report_evidencereporter');
        $DB->set_field('files', 'filesize', 900 * 1024, ['filearea' => archives::FILEAREA, 'itemid' => $id]);
        $DB->set_field_select('files', 'filesize', 0, "filearea = ? AND filename = '.'", [archives::FILEAREA]);

        $sink = $this->redirectMessages();
        $this->assertTrue(archives::queue_download($id, $admin));
        $this->assertTrue(archives::download_pending($id, $admin));
        $this->assertFalse(archives::queue_download($id, $admin), 'Already asked for');
        ob_start();
        $this->runAdhocTasks(\report_evidencereporter\task\archive_download::class);
        ob_end_clean();
        $messages = $sink->get_messages();
        $sink->close();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('download is ready', $messages[0]->subject);

        $parts = archives::download_files($id, $admin);
        $this->assertCount(2, $parts);
        $this->assertStringContainsString('part 1 of 2', $parts[0]->get_filename());
        $this->assertSame(2, $DB->count_records(exports::TABLE, ['type' => exports::TYPE_BULK]));
        $learners = [];
        foreach ($parts as $part) {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($part->copy_content_to_temp()));
            $this->assertSame(3, $zip->numFiles);
            $this->assertStringContainsString('Ruby Reyes', $zip->getFromName('index.csv'));
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $learners[] = $zip->getNameIndex($i);
            }
            $zip->close();
        }
        $this->assertCount(4, array_unique($learners), 'Different learners in each part');

        // Interrupted after the first part: only the second is made again.
        $first = (int) $parts[0]->get_id();
        $parts[1]->delete();
        $parts = archives::build_download($id);
        $this->assertCount(2, $parts);
        $this->assertSame($first, (int) $parts[0]->get_id());

        // Old downloads go; the archive stays.
        $DB->set_field('files', 'timecreated', time() - 8 * DAYSECS, ['id' => $first]);
        $this->assertSame(1, archives::delete_downloads());
        $this->assertCount(1, archives::download_files($id, $admin));
        archives::remove_users([(int) $d->ruby->id]);
        $this->assertSame([], archives::download_files($id, $admin));
        $this->assertCount(1, archives::files($id));
    }

    /**
     * Temporary files are cleared as it goes, and two learners with the same name and ID number each keep their file.
     */
    public function test_temp_files_and_names(): void {
        $d = $this->setup_data();
        foreach ([1, 2] as $n) {
            $this->getDataGenerator()->create_and_enrol($d->course, 'student', ['firstname' => 'Sam', 'lastname' => 'Same',
                'idnumber' => 'S100']);
        }
        $before = glob(get_request_storage_directory() . '/*', GLOB_ONLYDIR);
        $id = archives::build((int) $d->course->id);
        archives::build_download($id);
        $this->assertSame($before, glob(get_request_storage_directory() . '/*', GLOB_ONLYDIR));
        $this->assertCount(4, archives::files($id));
        $this->assertEquals(4, archives::get($id)->learners);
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
