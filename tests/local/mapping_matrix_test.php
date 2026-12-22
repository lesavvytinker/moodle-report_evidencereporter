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

#[\PHPUnit\Framework\Attributes\CoversClass(mapping_matrix::class)]
/**
 * Tests for the mapping matrix.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\mapping_matrix
 */
final class mapping_matrix_test extends \advanced_testcase {
    /**
     * Rows in tree order, ticks for direct links, "via unit" for links higher up, and gaps on uncovered criteria.
     */
    public function test_build(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'core_competency');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $fw = $cgen->create_framework();
        $make = fn($idnumber, $parent = 0) => (int) $cgen->create_competency(['competencyframeworkid' => $fw->get('id'),
            'idnumber' => $idnumber, 'shortname' => $idnumber, 'parentid' => $parent])->get('id');
        $unit = $make('CHCCCS007');
        $e1 = $make('E1', $unit);
        $pc11 = $make('PC1.1', $e1);
        $pc12 = $make('PC1.2', $e1);
        $e2 = $make('E2', $unit);
        $pc21 = $make('PC2.1', $e2);
        $other = $make('CHCLEG001');
        $course = $gen->create_course();
        foreach ([$unit, $other] as $id) {
            $cgen->create_course_competency(['courseid' => $course->id, 'competencyid' => $id]);
        }
        $a = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Case study']);
        $b = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Role play']);
        $c = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Other unit']);
        $gen->create_module('assign', ['course' => $course->id, 'name' => 'Not linked']);
        foreach ([[$a, $pc11], [$a, $pc12], [$b, $e1], [$c, $other]] as [$cm, $comp]) {
            $cgen->create_course_module_competency(['cmid' => $cm->cmid, 'competencyid' => $comp]);
        }
        $DB->insert_record(tool_details::TABLE, (object) ['cmid' => $a->cmid, 'toolversion' => 'v2.1', 'reviewedby' => '',
            'timemodified' => time()]);

        $matrix = mapping_matrix::build((int) $course->id, $unit);
        $this->assertSame(['Case study', 'Role play'], array_map(fn($t) => $t->name, $matrix->tasks));
        $this->assertSame('v2.1', $matrix->tasks[0]->version);
        $this->assertSame(['CHCCCS007', 'E1', 'PC1.1', 'PC1.2', 'E2', 'PC2.1'], array_map(fn($r) => $r->idnumber, $matrix->rows));
        $this->assertSame([0, 1, 2, 2, 1, 2], array_map(fn($r) => $r->depth, $matrix->rows));
        $rows = [];
        foreach ($matrix->rows as $row) {
            $rows[$row->idnumber] = $row;
        }
        $this->assertSame(mapping_matrix::DIRECT, $rows['PC1.1']->cells[$a->cmid]);
        $this->assertSame(mapping_matrix::INHERITED, $rows['PC1.1']->cells[$b->cmid], 'Role play is linked to E1');
        $this->assertSame(mapping_matrix::DIRECT, $rows['E1']->cells[$b->cmid]);
        $this->assertNull($rows['PC2.1']->cells[$a->cmid]);
        $this->assertFalse($rows['PC2.1']->covered);
        $this->assertFalse($rows['E2']->covered);
        $this->assertTrue($rows['CHCCCS007']->covered, 'Covered because something under it is');
        $this->assertSame(1, $matrix->gaps, 'Only PC2.1: gaps are counted on criteria');

        [$columns, $lines] = mapping_matrix::table($matrix);
        $this->assertSame('Case study (v2.1)', $columns[2]);
        $this->assertSame('✓', $lines[2][2]);
        $this->assertSame(get_string('mminherited', 'report_evidencereporter'), $lines[2][3]);
        $this->assertSame(get_string('mmgap', 'report_evidencereporter'), end($lines)[4]);

        $html = mapping_matrix::html($matrix);
        $this->assertStringContainsString('Role play', $html);
        $this->assertStringContainsString('table-warning', $html);
        $this->assertStringStartsWith('%PDF', mapping_matrix::pdf($matrix, 'Course'));
    }

    /**
     * A unit nothing is linked to yet says so.
     */
    public function test_no_tasks(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $cgen = $this->getDataGenerator()->get_plugin_generator('core_competency');
        $fw = $cgen->create_framework();
        $unit = (int) $cgen->create_competency(['competencyframeworkid' => $fw->get('id')])->get('id');
        $course = $this->getDataGenerator()->create_course();
        $matrix = mapping_matrix::build((int) $course->id, $unit);
        $this->assertSame([], $matrix->tasks);
        $this->assertSame(1, $matrix->gaps);
        $this->assertStringContainsString(get_string('mmnotasks', 'report_evidencereporter'), mapping_matrix::html($matrix));
    }

    /**
     * An item the Mapping tracker has confirmed as covered (below its target) shows the confirmation in the matrix,
     * its table and the PDF.
     */
    public function test_confirmations(): void {
        if (!method_exists('\\block_mappingtracker\\local\\coverage', 'confirm')) {
            $this->markTestSkipped('Needs Mapping tracker 0.6.0 or later.');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'core_competency');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $fw = $cgen->create_framework();
        $unit = (int) $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'CHCCCS019',
            'shortname' => 'CHCCCS019'])->get('id');
        $pe = (int) $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'PE1',
            'shortname' => 'PE1 crisis intervention on at least 3 occasions', 'parentid' => $unit])->get('id');
        $course = $gen->create_course();
        foreach ([$unit, $pe] as $id) {
            $cgen->create_course_competency(['courseid' => $course->id, 'competencyid' => $id]);
        }
        $task = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Observation']);
        $cgen->create_course_module_competency(['cmid' => $task->cmid, 'competencyid' => $pe]);

        $this->assertTrue(\block_mappingtracker\local\coverage::confirm(
            (int) $course->id,
            $pe,
            'Items 18, 19 and 20 are three occasions.'
        ));
        $matrix = mapping_matrix::build((int) $course->id, $unit);
        $row = array_values(array_filter($matrix->rows, fn($r) => $r->id === $pe))[0];
        $this->assertStringContainsString('Items 18, 19 and 20 are three occasions.', $row->confirmed);
        [, $lines] = mapping_matrix::table($matrix);
        $this->assertStringContainsString('three occasions', end($lines)[array_key_last(end($lines))]);
        $this->assertStringContainsString('Confirmed covered by', mapping_matrix::html($matrix));
    }
}
