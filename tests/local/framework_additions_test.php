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

#[\PHPUnit\Framework\Attributes\CoversClass(framework_additions::class)]
/**
 * Tests for adding competencies to an existing framework from a framework CSV.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\framework_additions
 */
final class framework_additions_test extends \advanced_testcase {
    /** @var string The Import competency framework header. */
    private const HEADER = "Parent ID number,ID number,Short name,Description,Description format,Scale values,"
        . "Scale configuration,Rule type (optional),Rule outcome (optional),Rule config (optional),"
        . "Cross-referenced competency ID numbers,Exported ID (optional),Is framework,Taxonomy\n";

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        $this->setAdminUser();
    }

    /**
     * A framework with one unit, one element and one PC.
     *
     * @return int framework id
     */
    private function framework(): int {
        $cgen = $this->getDataGenerator()->get_plugin_generator('core_competency');
        $framework = $cgen->create_framework(['shortname' => 'CHC52025 Diploma', 'idnumber' => 'CHC52025']);
        $fid = (int) $framework->get('id');
        $unit = $cgen->create_competency(['competencyframeworkid' => $fid, 'idnumber' => 'CHCLEG003',
            'shortname' => 'CHCLEG003 Manage legal and ethical compliance']);
        $element = $cgen->create_competency(['competencyframeworkid' => $fid, 'idnumber' => 'CHCLEG003_E1',
            'shortname' => 'E1 Identify requirements', 'parentid' => $unit->get('id')]);
        $cgen->create_competency(['competencyframeworkid' => $fid, 'idnumber' => 'CHCLEG003_PC1.1',
            'shortname' => '1.1 Identify legal requirements', 'parentid' => $element->get('id')]);
        return $fid;
    }

    /**
     * A new unit is added under the right parents, whatever order the file is in; existing ones are left alone; a
     * second run adds nothing.
     */
    public function test_add_new_unit(): void {
        global $DB;
        $fid = $this->framework();
        $csv = self::HEADER
            . ",CHC52025,CHC52025 Diploma,,1,\"Not yet competent,Competent\",,,,,,,1,\n"
            . ",CHCLEG003,CHCLEG003 Manage legal and ethical compliance,,1,,,,,,,,,\n"
            . "CHCLEG003,CHCLEG003_E1,E1 Identify requirements,,1,,,,,,,,,\n"
            . "CHCLEG003_E1,CHCLEG003_PC1.1,1.1 Identify legal requirements,,1,,,,,,,,,\n"
            . "CHCLEG003_E1,CHCLEG003_PC1.2,1.2 Check compliance,<p>PC 1.2</p>,1,,,,,,,,,\n"
            . "CHCCCS033_E1,CHCCCS033_PC1.1,1.1 Read individualised plan,,1,,,,,,,,,\n"
            . ",CHCCCS033,CHCCCS033 Identify and report abuse,,1,,,,,,,,,\n"
            . "CHCCCS033,CHCCCS033_E1,E1 Identify signs of abuse,,1,,,,,,,,,\n";

        $preview = framework_additions::preview($csv, $fid);
        $this->assertSame([], $preview->errors);
        $this->assertSame(4, $preview->counts['add']);
        $this->assertSame(3, $preview->counts['same']);
        $this->assertSame(0, $preview->counts['error']);

        $this->assertSame(4, framework_additions::apply($csv, $fid));
        $ids = $DB->get_records_menu('competency', ['competencyframeworkid' => $fid], '', 'idnumber, id');
        $this->assertCount(7, $ids);
        $pc = $DB->get_record('competency', ['idnumber' => 'CHCCCS033_PC1.1']);
        $this->assertEquals($ids['CHCCCS033_E1'], $pc->parentid);
        $this->assertEquals(0, $DB->get_field('competency', 'parentid', ['idnumber' => 'CHCCCS033']));
        $this->assertEquals($ids['CHCLEG003_E1'], $DB->get_field(
            'competency',
            'parentid',
            ['idnumber' => 'CHCLEG003_PC1.2']
        ));
        $this->assertStringContainsString('/' . $ids['CHCCCS033'] . '/', $pc->path);

        $again = framework_additions::preview($csv, $fid);
        $this->assertSame(0, $again->counts['add']);
        $this->assertSame(0, framework_additions::apply($csv, $fid));
    }

    /**
     * Problems: a different framework's file, missing columns, missing parents, duplicates, renamed or moved
     * competencies (reported, not changed).
     */
    public function test_problems(): void {
        global $DB;
        $fid = $this->framework();

        $other = self::HEADER . ",CHC43015,Cert IV,,1,,,,,,,,1,\n";
        $this->assertCount(1, framework_additions::preview($other, $fid)->errors);
        $this->assertCount(1, framework_additions::preview("ID number,Short name\nA,B\n", $fid)->errors);

        $csv = self::HEADER
            . ",CHCLEG003,CHCLEG003 Renamed unit,,1,,,,,,,,,\n"
            . ",CHCLEG003_PC1.1,1.1 Identify legal requirements,,1,,,,,,,,,\n"
            . "NOPE,X1,Orphan,,1,,,,,,,,,\n"
            . "X1,X2,Child of orphan,,1,,,,,,,,,\n"
            . ",NEW1,New unit,,1,,,,,,,,,\n"
            . ",NEW1,New unit again,,1,,,,,,,,,\n";
        $preview = framework_additions::preview($csv, $fid);
        $byid = [];
        foreach ($preview->rows as $row) {
            $byid[$row->idnumber][] = $row->status;
        }
        $this->assertSame(['different'], $byid['CHCLEG003']);
        $this->assertSame(['different'], $byid['CHCLEG003_PC1.1'], 'At the top level in the file, under E1 in Moodle');
        $this->assertSame(['error'], $byid['X1']);
        $this->assertSame(['error'], $byid['X2']);
        $this->assertSame(['add', 'error'], $byid['NEW1']);

        $this->assertSame(1, framework_additions::apply($csv, $fid));
        $this->assertSame(
            'CHCLEG003 Manage legal and ethical compliance',
            $DB->get_field('competency', 'shortname', ['idnumber' => 'CHCLEG003'])
        );
        $this->assertFalse($DB->record_exists('competency', ['idnumber' => 'X1']));
    }

    /**
     * Only frameworks the user can manage are offered.
     */
    public function test_frameworks(): void {
        $fid = $this->framework();
        $this->assertArrayHasKey($fid, framework_additions::frameworks());
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame([], framework_additions::frameworks());
    }
}
