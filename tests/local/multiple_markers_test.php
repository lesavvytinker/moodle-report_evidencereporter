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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/assign/tests/generator.php');

#[\PHPUnit\Framework\Attributes\CoversClass(multiple_markers::class)]
/**
 * Tests for assignments with several markers (Moodle 5.2 and later): the marks in the evidence, what's still to mark, and
 * who counts as having assessed the learner.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\multiple_markers
 */
final class multiple_markers_test extends \advanced_testcase {
    use \mod_assign_test_generator;

    /**
     * An assignment for a unit marked by Asha and Ben, averaged and rounded up; Ellie has submitted. Colin also teaches.
     *
     * @return \stdClass
     */
    private function setup_data(): \stdClass {
        if (!multiple_markers::supported()) {
            $this->markTestSkipped('Multiple markers came in Moodle 5.2');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'core_competency');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $d = new \stdClass();
        $d->course = $gen->create_course(['shortname' => 'CHC1']);
        $fw = $cgen->create_framework();
        $d->unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'shortname' => 'CHCCCS007']);
        $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $d->unit->get('id')]);
        foreach (['asha' => 'Asha', 'ben' => 'Ben', 'colin' => 'Colin'] as $key => $name) {
            $d->$key = $gen->create_and_enrol($d->course, 'editingteacher', ['firstname' => $name, 'lastname' => 'Assessor']);
        }
        $d->ellie = $gen->create_and_enrol($d->course, 'student', ['firstname' => 'Ellie', 'lastname' => 'Learner']);
        $d->assign = $this->create_instance($d->course, ['name' => 'Case study', 'grade' => 100, 'submissiondrafts' => 0,
            'markingworkflow' => 1, 'markingallocation' => 1, 'markercount' => 2, 'multimarkmethod' => 'average',
            'multimarkrounding' => 3, 'assignsubmission_onlinetext_enabled' => 1, 'assignfeedback_comments_enabled' => 1]);
        $d->cm = get_fast_modinfo($d->course)->get_cm($d->assign->get_course_module()->id);
        $cgen->create_course_module_competency(['cmid' => $d->cm->id, 'competencyid' => $d->unit->get('id')]);
        $this->setUser($d->ellie);
        $notices = [];
        $d->assign->save_submission((object) ['onlinetext_editor' => ['itemid' => file_get_unused_draft_itemid(),
            'text' => 'My case study', 'format' => FORMAT_HTML]], $notices);
        $this->setAdminUser();
        $d->assign->update_allocated_markers((int) $d->ellie->id, [(int) $d->asha->id, (int) $d->ben->id]);
        return $d;
    }

    /**
     * A marker gives their mark, as the grader does.
     *
     * @param \stdClass $d
     * @param \stdClass $marker
     * @param float $mark
     */
    private function mark(\stdClass $d, \stdClass $marker, float $mark): void {
        $this->setUser($marker);
        $grade = $d->assign->get_user_grade($d->ellie->id, true);
        $grade->grader = $marker->id;
        $d->assign->update_mark($grade, $mark, 'readyforreview');
        $this->setAdminUser();
        attempts::reset_cache();
    }

    /**
     * Ellie's cell on the marking page, as a marker sees it.
     *
     * @param \stdClass $d
     * @param \stdClass $marker
     * @return \stdClass cell, counts
     */
    private function page(\stdClass $d, \stdClass $marker): \stdClass {
        $this->setUser($marker);
        $grid = marking::build((int) $d->course->id);
        $this->setAdminUser();
        return (object) ['cell' => $grid->rows[0]->cells[$d->cm->id], 'counts' => $grid->counts];
    }

    /**
     * The marking page says how many markers are done, and doesn't count work a marker has already done their part of.
     */
    public function test_marking_page(): void {
        $d = $this->setup_data();
        $page = $this->page($d, $d->asha);
        $this->assertSame(marking::STATUS_TOMARK, $page->cell->status);
        $this->assertSame('0 of 2 markers done', $page->cell->markers);
        $this->assertSame(1, $page->counts->tomark);

        $this->mark($d, $d->asha, 60);
        $page = $this->page($d, $d->asha);
        $this->assertSame(marking::STATUS_TOMARK, $page->cell->status, 'Not marked until both have');
        $this->assertTrue($page->cell->minedone);
        $this->assertSame(0, $page->counts->tomark);
        $page = $this->page($d, $d->ben);
        $this->assertSame('1 of 2 markers done', $page->cell->markers);
        $this->assertSame(1, $page->counts->tomark, 'Still Ben\'s to do');

        $this->mark($d, $d->ben, 75);
        $page = $this->page($d, $d->ben);
        $this->assertNotSame(marking::STATUS_TOMARK, $page->cell->status);
        $this->assertStringContainsString('68', $page->cell->grade);
        $this->assertSame('', $page->cell->markers);
    }

    /**
     * Each marker's mark and how the grade was worked out: in the summary and pack for staff, not for the learner; staff
     * names redacted when asked; a marker taken off the learner still shows.
     */
    public function test_evidence(): void {
        $d = $this->setup_data();
        $this->mark($d, $d->asha, 60);
        $this->mark($d, $d->ben, 75);
        $scope = scope::for_unit((int) $d->ellie->id, (int) $d->unit->get('id'));
        $attempt = summary::build((int) $d->ellie->id, $scope)->competencies[0]->attempts[0];
        $this->assertCount(2, $attempt->markers);
        $this->assertStringContainsString('Asha Assessor: 60', $attempt->markers[0]);
        $this->assertStringContainsString('Ben Assessor: 75', $attempt->markers[1]);
        $this->assertSame('Final grade: average of the marks, rounded up.', $attempt->markersmethod);
        $this->assertNotEmpty((new evidence_pack((int) $d->ellie->id, $scope))->build());

        attempts::reset_cache();
        $identity = new identity($d->ellie, false, false, true);
        $attempt = summary::build((int) $d->ellie->id, $scope, $identity)->competencies[0]->attempts[0];
        $this->assertStringNotContainsString('Asha', $attempt->markers[0]);

        attempts::reset_cache();
        $this->setUser($d->ellie);
        $attempt = summary::build((int) $d->ellie->id, $scope)->competencies[0]->attempts[0] ?? null;
        $this->assertEmpty($attempt->markers ?? []);
        $this->setAdminUser();

        $d->assign->update_allocated_markers((int) $d->ellie->id, [(int) $d->asha->id, (int) $d->colin->id]);
        attempts::reset_cache();
        $lines = summary::build((int) $d->ellie->id, $scope)->competencies[0]->attempts[0]->markers;
        $this->assertStringContainsString('Colin Assessor: not marked yet', $lines[1]);
        $this->assertStringContainsString('no longer allocated', $lines[2]);
    }

    /**
     * Every marker counts as having assessed the learner: none can review an appeal against the result.
     */
    public function test_independence(): void {
        $d = $this->setup_data();
        $this->mark($d, $d->asha, 60);
        $this->mark($d, $d->ben, 75);
        $this->assertEqualsCanonicalizing(
            [(int) $d->asha->id, (int) $d->ben->id],
            multiple_markers::marker_ids((int) $d->cm->id, (int) $d->ellie->id)
        );
        $id = appeals::lodge((int) $d->course->id, (int) $d->ellie->id, (int) $d->cm->id, 0, 'I met it');
        $appeal = appeals::get($id);
        $this->assertSame([(int) $d->colin->id], array_keys(appeals::possible_reviewers($appeal)));
        $unit = [(int) $d->ellie->id, (int) $d->course->id, (int) $d->unit->get('id')];
        $this->assertTrue(multiple_markers::marked_unit((int) $d->ben->id, ...$unit));
        $this->assertFalse(multiple_markers::marked_unit((int) $d->colin->id, ...$unit));
        $this->expectException(\moodle_exception::class);
        appeals::assign($appeal, (int) $d->ben->id);
    }

    /**
     * The pre-use review and assessor guide say how many markers there are; one marker shows nothing.
     */
    public function test_tool(): void {
        $d = $this->setup_data();
        $facts = tool_review::facts($d->cm);
        $this->assertStringContainsString('2 markers: average of the marks, rounded up', $facts['workflow']['value']);
        $single = $this->getDataGenerator()->create_module('assign', ['course' => $d->course->id, 'markingworkflow' => 1,
            'markingallocation' => 1, 'markercount' => 1]);
        $cm = get_fast_modinfo($d->course)->get_cm($single->cmid);
        $this->assertSame(get_string('yes'), tool_review::facts($cm)['workflow']['value']);
    }
}
