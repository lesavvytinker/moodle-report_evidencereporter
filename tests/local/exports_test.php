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

#[\PHPUnit\Framework\Attributes\CoversClass(exports::class)]
/**
 * Tests for the export register.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\exports
 */
final class exports_test extends \advanced_testcase {
    /**
     * A file to export.
     *
     * @param string $content
     * @return string Path
     */
    private function file(string $content): string {
        $path = make_request_directory() . '/export.zip';
        file_put_contents($path, $content);
        return $path;
    }

    /**
     * An export is recorded with its checksum; the same file is found, a changed one isn't.
     */
    public function test_log_and_check(): void {
        $this->resetAfterTest();
        $staff = $this->getDataGenerator()->create_user(['firstname' => 'Mia', 'lastname' => 'Manager']);
        $learner = $this->getDataGenerator()->create_user(['firstname' => 'Finn', 'lastname' => 'Fraser']);
        $this->setUser($staff);
        $path = $this->file('pack contents');
        $id = exports::log(exports::TYPE_PACK, $path, 'Evidence pack - Finn.zip', ['learnerid' => $learner->id,
            'learners' => 1, 'description' => 'Framework: CHC52025', 'includefeedback' => 1, 'redactstaff' => 1,
            'manifest' => "path,bytes,sha256\n"]);

        $matches = exports::find_file($this->file('pack contents'));
        $this->assertCount(1, $matches);
        $this->assertEquals($id, $matches[0]->id);
        $this->assertSame(hash('sha256', 'pack contents'), $matches[0]->sha256);
        $this->assertSame(hash('sha256', "path,bytes,sha256\n"), $matches[0]->manifestsha256);
        $this->assertSame([], exports::find_file($this->file('pack contents.')), 'One character changed');

        $row = exports::row($matches[0]);
        $this->assertSame('Mia Manager', $row[get_string('exportby', 'report_evidencereporter')]);
        $this->assertSame('Finn Fraser', $row[get_string('exportlearner', 'report_evidencereporter')]);
        $this->assertSame(
            get_string('exportredactstaff', 'report_evidencereporter'),
            $row[get_string('exportredaction', 'report_evidencereporter')]
        );

        exports::set_sent_to($id, '  ASQA audit, January 2027  ');
        $entry = exports::find_file($path)[0];
        $this->assertSame('ASQA audit, January 2027', $entry->sentto);
        $this->assertEquals($staff->id, $entry->notedby);
    }

    /**
     * Filters by type, date and learner, newest first.
     */
    public function test_get_all(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $learner = $this->getDataGenerator()->create_user();
        $old = exports::log(exports::TYPE_BULK, $this->file('a'), 'Bulk.zip', ['learners' => 20]);
        $DB->set_field(exports::TABLE, 'timecreated', time() - 100 * DAYSECS, ['id' => $old]);
        $sample = exports::log(exports::TYPE_SAMPLE, $this->file('b'), 'Sample.zip', ['sampleid' => 3, 'learners' => 6]);
        $pack = exports::log(exports::TYPE_PACK, $this->file('c'), 'Pack.zip', ['learnerid' => $learner->id]);

        $this->assertSame([$pack, $sample, $old], array_map(fn($e) => (int) $e->id, exports::get_all()));
        $this->assertSame([$sample], array_map(fn($e) => (int) $e->id, exports::get_all(['type' => exports::TYPE_SAMPLE])));
        $this->assertCount(2, exports::get_all(['from' => time() - 30 * DAYSECS]));
        $this->assertSame([$pack], array_map(fn($e) => (int) $e->id, exports::get_all(['learnerid' => $learner->id])));
    }

    /**
     * Deleting a learner's data anonymises their entries; the record of what was sent stays.
     */
    public function test_privacy(): void {
        global $DB;
        $this->resetAfterTest();
        $staff = $this->getDataGenerator()->create_user();
        $learner = $this->getDataGenerator()->create_user();
        $this->setUser($staff);
        $id = exports::log(
            exports::TYPE_PACK,
            $this->file('x'),
            'Evidence pack - Finn Fraser.zip',
            ['learnerid' => $learner->id]
        );
        $context = \context_system::instance();
        \report_evidencereporter\privacy\provider::delete_data_for_users(
            new \core_privacy\local\request\approved_userlist($context, 'report_evidencereporter', [$learner->id, $staff->id])
        );
        $entry = $DB->get_record(exports::TABLE, ['id' => $id], '*', MUST_EXIST);
        $this->assertEquals(0, $entry->learnerid);
        $this->assertEquals(0, $entry->userid);
        $this->assertStringNotContainsString('Finn', $entry->filename);
        $this->assertSame(hash('sha256', 'x'), $entry->sha256);
    }
}
