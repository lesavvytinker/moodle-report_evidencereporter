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

#[\PHPUnit\Framework\Attributes\CoversClass(validation_schedule::class)]
/**
 * Tests for the master validation schedule.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\validation_schedule
 */
final class validation_schedule_test extends \advanced_testcase {
    /**
     * A category with two courses, each delivering one unit (unit > element > criterion) through one assignment with a
     * pass mark of 50.
     *
     * @return stdClass
     */
    private function setup_category(): stdClass {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $d = new stdClass();
        $d->category = $gen->create_category(['name' => 'CHC52025']);
        $sub = $gen->create_category(['name' => 'Term 1 2027', 'parent' => $d->category->id]);
        $d->units = [];
        $d->tasks = [];
        $d->courses = [];
        foreach (['CHCCCS007', 'CHCDIV001'] as $code) {
            $course = $gen->create_course(['category' => $sub->id, 'shortname' => $code . ' T1 2027']);
            $fw = $cgen->create_framework(['shortname' => $code, 'idnumber' => $code . '-FW']);
            $unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => $code,
                'shortname' => 'Unit ' . $code]);
            $element = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'parentid' => $unit->get('id')]);
            $pc = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'parentid' => $element->get('id')]);
            $cgen->create_course_competency(['courseid' => $course->id, 'competencyid' => $pc->get('id')]);
            $task = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Task ' . $code, 'grade' => 100]);
            $cgen->create_course_module_competency(['cmid' => $task->cmid, 'competencyid' => $pc->get('id')]);
            $item = \grade_item::fetch(['courseid' => $course->id, 'itemtype' => 'mod', 'itemmodule' => 'assign',
                'iteminstance' => $task->id, 'itemnumber' => 0]);
            $item->gradepass = 50;
            $item->update();
            $d->units[$code] = (int) $unit->get('id');
            $d->tasks[$code] = $task;
            $d->courses[$code] = $course;
            $d->items[$code] = $item;
            // Built long ago, so only later changes count as changed since a validation.
            $DB->set_field('course_modules', 'added', time() - 1000 * DAYSECS, ['id' => $task->cmid]);
            rebuild_course_cache((int) $course->id, true);
        }
        return $d;
    }

    /**
     * A finalised validation of a unit at a time, with some disagreements.
     *
     * @param stdClass $d
     * @param string $code
     * @param int $time When it was finalised
     * @param int $disagree How many sampled judgements validators disagreed with (of 3)
     */
    private function validate(stdClass $d, string $code, int $time, int $disagree): void {
        global $DB;
        $sampleid = $DB->insert_record(sampling::TABLE, (object) ['name' => 'Sample', 'filters' => '{}', 'seed' => 1,
            'population' => 3, 'populationhash' => sha1('x'), 'createdby' => 2, 'timecreated' => $time,
            'timemodified' => $time]);
        $id = validation::create('Validation ' . $code, (int) $sampleid);
        foreach ([0, 1, 2] as $n) {
            $learner = $this->getDataGenerator()->create_user();
            $itemid = $DB->insert_record(sampling::ITEMS, (object) ['sampleid' => $sampleid, 'userid' => $learner->id,
                'competencyid' => $d->units[$code], 'courseid' => $d->courses[$code]->id, 'assessorid' => 2,
                'result' => 'Competent', 'proficiency' => 1, 'mark' => null, 'judged' => $time, 'groupkey' => '',
                'reason' => 'drawn', 'replacesid' => 0, 'removed' => 0, 'removedreason' => null, 'removedby' => 0,
                'timeremoved' => 0, 'timecreated' => $time]);
            validation::set_judgement($id, (int) $itemid, $n < $disagree ? 'disagree' : 'agree', $n < $disagree ? 'Why' : '');
        }
        validation::add_validator($id, (object) ['userid' => 0, 'name' => 'Vera', 'declared' => 1, 'independent' => 1]);
        foreach (validation::get_validators($id) as $validator) {
            validation::confirm((int) $validator->id, 'Signed validation report received');
        }
        $this->assertSame([], validation::finalise($id));
        $DB->set_field(validation::TABLE, 'timefinalised', $time, ['id' => $id]);
    }

    /**
     * Never validated is due now; a validation sets the due date by risk (five years unrated, one year high); overdue
     * and due soon; disagreements, tools not reviewed and tools changed since show as data.
     */
    public function test_build(): void {
        $d = $this->setup_category();
        $now = time();
        $rows = validation_schedule::build((int) $d->category->id, $now);
        $this->assertCount(2, $rows);
        $row = $rows[$d->units['CHCCCS007']];
        $this->assertSame('never', $row->status);
        $this->assertNull($row->due);
        $this->assertSame(1, $row->tools);
        $this->assertSame(1, $row->toolsnotreviewed);

        // Validated 18 months ago with one disagreement: unrated means 5 years, so on schedule.
        $this->validate($d, 'CHCCCS007', $now - 548 * DAYSECS, 1);
        $row = validation_schedule::build((int) $d->category->id, $now)[$d->units['CHCCCS007']];
        $this->assertSame('ok', $row->status);
        $this->assertSame(1, $row->disagreements);
        $this->assertSame(5, $row->years);
        $this->assertSame(0, $row->toolschanged);

        // Rated high: due a year after, so overdue. Then medium: due two years after, six months away, so on schedule.
        validation_schedule::rate($d->units['CHCCCS007'], 'high', 'Disagreements last time');
        $row = validation_schedule::build((int) $d->category->id, $now)[$d->units['CHCCCS007']];
        $this->assertSame('overdue', $row->status);
        $this->assertSame('high', $row->risk);
        validation_schedule::rate($d->units['CHCCCS007'], 'medium', 'Fixed');
        $row = validation_schedule::build((int) $d->category->id, $now)[$d->units['CHCCCS007']];
        $this->assertSame('ok', $row->status);
        $this->assertCount(2, validation_schedule::history($d->units['CHCCCS007']));
        $this->assertSame('medium', validation_schedule::history($d->units['CHCCCS007'])[0]->risk);

        // Validated just under two years ago, medium: due soon.
        $this->validate($d, 'CHCDIV001', $now - 700 * DAYSECS, 0);
        validation_schedule::rate($d->units['CHCDIV001'], 'medium', '');
        $row = validation_schedule::build((int) $d->category->id, $now)[$d->units['CHCDIV001']];
        $this->assertSame('duesoon', $row->status);

        // Tool details changed after the validation: counted as changed.
        tool_details::save((int) $d->tasks['CHCCCS007']->cmid, (object) ['toolversion' => '2.0']);
        $row = validation_schedule::build((int) $d->category->id, $now)[$d->units['CHCCCS007']];
        $this->assertSame(1, $row->toolschanged);

        // Sorted: due soon before on schedule.
        $sorted = array_keys(validation_schedule::sort(validation_schedule::build((int) $d->category->id, $now)));
        $this->assertSame([$d->units['CHCDIV001'], $d->units['CHCCCS007']], $sorted);
    }

    /**
     * Years by risk come from the settings, never more than five.
     */
    public function test_years(): void {
        $this->resetAfterTest();
        $this->assertSame(1, validation_schedule::years('high'));
        $this->assertSame(2, validation_schedule::years('medium'));
        $this->assertSame(5, validation_schedule::years('low'));
        $this->assertSame(5, validation_schedule::years(null));
        set_config('validationyearsmedium', 3, 'report_evidencereporter');
        $this->assertSame(3, validation_schedule::years('medium'));
        set_config('validationyearslow', 9, 'report_evidencereporter');
        $this->assertSame(5, validation_schedule::years('low'));
    }

    /**
     * The Not satisfactory rate: results below the pass mark in the last year.
     */
    public function test_results(): void {
        $d = $this->setup_category();
        $gen = $this->getDataGenerator();
        foreach ([80, 30, 90, 40] as $grade) {
            $learner = $gen->create_and_enrol($d->courses['CHCCCS007'], 'student');
            $d->items['CHCCCS007']->update_final_grade($learner->id, $grade, 'test');
        }
        $row = validation_schedule::build((int) $d->category->id)[$d->units['CHCCCS007']];
        $this->assertSame(4, $row->graded);
        $this->assertSame(50, $row->nsrate);
        $row = validation_schedule::build((int) $d->category->id)[$d->units['CHCDIV001']];
        $this->assertNull($row->nsrate);
    }
}
