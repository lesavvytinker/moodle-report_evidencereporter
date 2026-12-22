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

/**
 * Tests for the compliance dashboard.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\compliance
 */
final class compliance_test extends \advanced_testcase {
    /**
     * A qualification (category) with one course delivering one unit (unit > element > criterion) through one
     * assignment, three learners and an assessor.
     *
     * @return stdClass
     */
    private function setup_data(): stdClass {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $d = new stdClass();
        $d->category = $gen->create_category(['name' => 'CHC52025']);
        $d->course = $gen->create_course(['category' => $d->category->id, 'shortname' => 'CHCCCS007 T1 2027']);
        $fw = $cgen->create_framework(['shortname' => 'CHCCCS007', 'idnumber' => 'CHCCCS007-FW']);
        $unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'CHCCCS007',
            'shortname' => 'Develop and implement service programs']);
        $element = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'parentid' => $unit->get('id')]);
        $pc = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'parentid' => $element->get('id')]);
        $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $pc->get('id')]);
        $d->task = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Case study', 'grade' => 100]);
        $cgen->create_course_module_competency(['cmid' => $d->task->cmid, 'competencyid' => $pc->get('id')]);
        $d->unitid = (int) $unit->get('id');
        $d->learners = [];
        foreach (['Finn', 'Gabe', 'Hana'] as $name) {
            $d->learners[$name] = $gen->create_and_enrol($d->course, 'student', ['firstname' => $name, 'lastname' => 'Learner',
                'email' => strtolower($name) . '@example.com']);
        }
        $d->assessor = $gen->create_and_enrol($d->course, 'editingteacher', ['firstname' => 'Asha', 'lastname' => 'Assessor']);
        // Finn is Competent; Gabe has a grade; Hana hasn't started.
        $DB->insert_record('competency_usercompcourse', (object) ['userid' => $d->learners['Finn']->id,
            'courseid' => $d->course->id, 'competencyid' => $d->unitid, 'proficiency' => 1, 'grade' => 2,
            'timecreated' => time(), 'timemodified' => time(), 'usermodified' => 2]);
        $item = \grade_item::fetch(['courseid' => $d->course->id, 'itemtype' => 'mod', 'itemmodule' => 'assign',
            'iteminstance' => $d->task->id, 'itemnumber' => 0]);
        $item->update_final_grade($d->learners['Gabe']->id, 40, 'test');
        return $d;
    }

    /**
     * A unit with an unreviewed tool is red, with the reason; its learners, assessor and improvement actions are
     * counted; the totals add up; learners get a status each.
     */
    public function test_units_and_totals(): void {
        $d = $this->setup_data();
        improvements::create((object) ['source' => 'staff', 'courseid' => $d->course->id, 'finding' => 'Instructions unclear',
            'action' => 'Rewrite them', 'duedate' => time() - DAYSECS]);
        $rows = compliance::units((int) $d->category->id);
        $this->assertCount(1, $rows);
        $row = $rows[$d->unitid];
        $this->assertSame(compliance::RED, $row->level);
        $this->assertSame(1, $row->tools);
        $this->assertSame(1, $row->toolsnotreviewed);
        $this->assertCount(3, $row->learners);
        $this->assertSame(1, $row->competent);
        $this->assertArrayHasKey((int) $d->assessor->id, $row->assessors);
        $this->assertCount(1, $row->improvements);
        $this->assertSame(1, $row->overdueactions);
        $this->assertStringContainsString('1 tool(s) without a current pre-use review', implode('; ', $row->reasons));
        $this->assertStringContainsString('Not validated yet', implode('; ', $row->reasons));
        $this->assertCount(7, compliance::checks($row));

        $totals = compliance::totals($rows);
        $this->assertSame(1, $totals->red);
        $this->assertSame(1, $totals->notreviewed);
        $this->assertSame(1, $totals->overdue);
        $this->assertSame(3, $totals->learners);
        $this->assertSame(1, $totals->overdueactions);

        $statuses = array_map(fn($l) => $l->status, compliance::learner_statuses($row));
        $this->assertSame('competent', $statuses[$d->learners['Finn']->id]);
        $this->assertSame('inprogress', $statuses[$d->learners['Gabe']->id]);
        $this->assertSame('notstarted', $statuses[$d->learners['Hana']->id]);

        $found = compliance::find_learners((int) $d->category->id, 'gabe@');
        $this->assertSame([(int) $d->learners['Gabe']->id], array_map('intval', array_keys($found)));
    }

    /**
     * The unit's audit pack has an index, the mapping matrix, a blank assessor guide and the CSVs, is in the export
     * register, and can hide learner names. Learners' evidence packs are queued as a bulk download.
     */
    public function test_unit_pack_and_learner_packs(): void {
        global $DB;
        $d = $this->setup_data();
        [$zippath, $filename, $count] = compliance::build_unit_pack((int) $d->category->id, $d->unitid, true);
        $this->assertFileExists($zippath);
        $this->assertStringStartsWith('Audit pack', $filename);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zippath));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $this->assertContains('index.html', $names);
        $this->assertNotEmpty(preg_grep('#^Mapping/.*\.pdf$#', $names));
        $this->assertNotEmpty(preg_grep('#^Assessment tools/.*\.pdf$#', $names));
        $this->assertContains('Learner results.csv', $names);
        $this->assertContains('Assessors and credentials.csv', $names);
        $results = $zip->getFromName('Learner results.csv');
        $this->assertStringNotContainsString('Finn', $results);
        $this->assertStringContainsString('Learner 1', $results);
        $this->assertStringContainsString('Competent', $results);
        $this->assertStringContainsString('Mapping to the unit', $zip->getFromName('index.html'));
        $zip->close();
        $this->assertSame($count, count($names));
        $this->assertTrue($DB->record_exists(exports::TABLE, ['type' => exports::TYPE_UNIT]));

        $this->assertSame(1, compliance::queue_learner_packs(
            (int) $d->category->id,
            $d->unitid,
            [(int) $d->learners['Finn']->id, (int) $d->learners['Gabe']->id],
            true,
            false
        ));
        $tasks = \core\task\manager::get_adhoc_tasks(\report_evidencereporter\task\bulk_download::class);
        $this->assertCount(1, $tasks);
        $data = reset($tasks)->get_custom_data();
        $this->assertSame($d->unitid, (int) $data->competencyid);
        $this->assertCount(2, $data->userids);
    }

    /**
     * Summaries: none checked with no time; all checked with time, then from the cache; a second unit in a sibling
     * qualification under the top category; filters, sorting and totals; forgetting clears the cache.
     */
    public function test_summaries_filters_and_sorting(): void {
        $d = $this->setup_data();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        // A second qualification beside the first, under a parent.
        $top = $gen->create_category(['name' => 'Community services']);
        $d->category->update(['parent' => $top->id]);
        $other = $gen->create_category(['name' => 'CHC43015', 'parent' => $top->id]);
        $course2 = $gen->create_course(['category' => $other->id, 'shortname' => 'CHCAGE011 T1 2027']);
        $fw = $cgen->create_framework(['shortname' => 'CHCAGE011', 'idnumber' => 'CHCAGE011-FW']);
        $unit2 = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'CHCAGE011',
            'shortname' => 'Provide support to people living with dementia']);
        $pc2 = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'parentid' => $unit2->get('id')]);
        $cgen->create_course_competency(['courseid' => $course2->id, 'competencyid' => $pc2->get('id')]);
        $topid = (int) $top->id;

        $none = compliance::summaries($topid, 0);
        $this->assertSame(2, $none->total);
        $this->assertSame(2, $none->pending);
        $this->assertSame([], $none->rows);

        $all = compliance::summaries($topid, 60);
        $this->assertSame(0, $all->pending);
        $this->assertCount(2, $all->rows);
        $s1 = $all->rows[$d->unitid];
        $s2 = $all->rows[(int) $unit2->get('id')];
        $this->assertSame([(int) $d->category->id => 'CHC52025'], $s1->branches);
        $this->assertSame([(int) $other->id => 'CHC43015'], $s2->branches);
        $this->assertSame(1, $s1->toolsnotreviewed);
        $this->assertSame(0, $s2->tools);
        $this->assertCount(3, $s1->learnerids);
        // From the cache, even with no time to check.
        $this->assertCount(2, compliance::summaries($topid, 0)->rows);

        $rows = $all->rows;
        $this->assertSame([$d->unitid], array_keys(compliance::filter_sort($rows, ['issue' => 'notreviewed'])));
        $this->assertSame([(int) $unit2->get('id')], array_keys(compliance::filter_sort($rows, ['issue' => 'notools'])));
        $inother = compliance::filter_sort($rows, ['branch' => (int) $other->id]);
        $this->assertSame([(int) $unit2->get('id')], array_keys($inother));
        $this->assertCount(1, compliance::filter_sort($rows, ['unit' => 'dementia']));
        $this->assertCount(1, compliance::filter_sort($rows, ['unit' => 'chcccs007 t1']));
        $byunit = array_keys(compliance::filter_sort($rows, [], 'unit'));
        $this->assertSame([(int) $unit2->get('id'), $d->unitid], $byunit, 'CHCAGE011 before CHCCCS007');
        $this->assertSame(array_reverse($byunit), array_keys(compliance::filter_sort($rows, [], 'unit', true)));
        $bylearners = compliance::filter_sort($rows, [], 'learners');
        $this->assertSame($d->unitid, array_key_first($bylearners), 'Units without learners last');

        $totals = compliance::totals_from_summaries($rows);
        $this->assertSame(2, $totals->units);
        $this->assertSame(2, $totals->red);
        $this->assertSame(3, $totals->learners);
        $this->assertSame(1, $totals->competent);

        compliance::forget($topid);
        $this->assertSame(2, compliance::summaries($topid, 0)->pending);
    }
}
