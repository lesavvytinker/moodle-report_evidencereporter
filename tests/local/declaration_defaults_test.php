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

use context_course;
use context_coursecat;
use stdClass;

#[\PHPUnit\Framework\Attributes\CoversClass(declaration_defaults::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(declaration_defaults_import::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(declarations::class)]
/**
 * Tests for default RA and LLN answers set for a course or category.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\declaration_defaults
 * @covers     \report_evidencereporter\local\declaration_defaults_import
 * @covers     \report_evidencereporter\local\declarations
 * @covers     \report_evidencereporter\observer
 */
final class declaration_defaults_test extends \advanced_testcase {
    /**
     * Category A > category B > course, with two assignments linked to a criterion, three learners and a teacher.
     *
     * @return stdClass
     */
    private function setup_data(): stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        declaration_defaults::reset_cache();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $d = new stdClass();
        $d->cata = $gen->create_category(['name' => 'Detention Services']);
        $d->catb = $gen->create_category(['name' => 'Intake', 'parent' => $d->cata->id]);
        $d->course = $gen->create_course(['category' => $d->catb->id]);
        $d->ctxa = context_coursecat::instance($d->cata->id);
        $d->ctxb = context_coursecat::instance($d->catb->id);
        $d->ctxc = context_course::instance($d->course->id);
        $framework = $cgen->create_framework();
        $unit = $cgen->create_competency(['competencyframeworkid' => $framework->get('id'), 'idnumber' => 'U1']);
        $pc = $cgen->create_competency(['competencyframeworkid' => $framework->get('id'), 'idnumber' => 'U1.PC1',
            'parentid' => $unit->get('id')]);
        $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $pc->get('id')]);
        foreach (['a1', 'a2'] as $name) {
            $assign = $gen->create_module('assign', ['course' => $d->course->id, 'grade' => 100]);
            $cgen->create_course_module_competency(['cmid' => $assign->cmid, 'competencyid' => $pc->get('id')]);
            $d->$name = get_fast_modinfo($d->course->id, -1)->get_cm($assign->cmid);
        }
        foreach (['l1', 'l2', 'l3'] as $name) {
            $d->$name = $gen->create_and_enrol($d->course, 'student', ['email' => $name . '@example.com']);
        }
        $d->teacher = $gen->create_and_enrol($d->course, 'editingteacher');
        return $d;
    }

    /**
     * A default's values.
     *
     * @param int|null $ra
     * @param int|null $lln
     * @param string $radetails
     * @param string $llndetails
     * @param string $basis
     * @return array
     */
    private function values(?int $ra, ?int $lln, string $radetails = '', string $llndetails = '', string $basis = 'Basis'): array {
        return ['ra' => $ra, 'lln' => $lln, 'radetails' => $radetails, 'llndetails' => $llndetails, 'basis' => $basis];
    }

    /**
     * Effective answers, with caches cleared.
     *
     * @param \cm_info $cm
     * @return stdClass[]
     */
    private function effective(\cm_info $cm): array {
        declaration_defaults::reset_cache();
        return declarations::get_effective($cm);
    }

    public function test_precedence(): void {
        $d = $this->setup_data();
        $this->setAdminUser();
        $this->assertCount(3, declarations::get_outstanding($d->a1));

        declaration_defaults::save($d->ctxa, 0, $this->values(0, 0, '', '', 'Enrolment interview'));
        $this->assertCount(0, declarations::get_outstanding($d->a1));
        $e = $this->effective($d->a1);
        $this->assertSame(0, (int) $e[$d->l1->id]->ra);
        $this->assertStringContainsString('Category default (Detention Services) for everyone', $e[$d->l1->id]->defaultra);
        $this->assertStringContainsString('Enrolment interview', $e[$d->l1->id]->defaultra);

        // The course's default for everyone beats the category's, field by field.
        declaration_defaults::save($d->ctxc, 0, $this->values(null, 1, '', 'Glossary provided'));
        $e = $this->effective($d->a1);
        $this->assertSame(1, (int) $e[$d->l1->id]->lln);
        $this->assertSame('Glossary provided', $e[$d->l1->id]->llndetails);
        $this->assertStringContainsString('Course default', $e[$d->l1->id]->defaultlln);
        $this->assertStringContainsString('Category default', $e[$d->l1->id]->defaultra);

        // A learner's own default, even in a category, beats the course's default for everyone.
        declaration_defaults::save($d->ctxb, (int) $d->l2->id, $this->values(1, null, 'Extra time (20 minutes)'));
        $e = $this->effective($d->a1);
        $this->assertSame(1, (int) $e[$d->l2->id]->ra);
        $this->assertSame('Extra time (20 minutes)', $e[$d->l2->id]->radetails);
        $this->assertStringContainsString('for this learner', $e[$d->l2->id]->defaultra);
        $this->assertSame(0, (int) $e[$d->l1->id]->ra);
    }

    public function test_detailed_adjustment_and_assessor_answers_beat_defaults(): void {
        $d = $this->setup_data();
        $this->setAdminUser();
        declaration_defaults::save($d->ctxc, 0, $this->values(0, 0));

        reasonable_adjustments::save((object) ['cmid' => $d->a1->id, 'userid' => $d->l3->id, 'adjtype' => 'reader',
            'details' => 'Questions read aloud', 'approvedby' => 'Coordinator']);
        $e = $this->effective($d->a1);
        $this->assertSame(1, (int) $e[$d->l3->id]->ra);
        $this->assertTrue(!empty($e[$d->l3->id]->fromadjustment));
        $this->assertTrue(empty($e[$d->l3->id]->defaultra));
        $this->assertNotEmpty($e[$d->l3->id]->defaultlln);

        $this->setUser($d->teacher);
        declarations::save($d->a1, [$d->l1->id => ['ra' => true, 'radetails' => 'Scribe', 'lln' => null, 'llndetails' => '']]);
        $e = $this->effective($d->a1);
        $this->assertSame(1, (int) $e[$d->l1->id]->ra);
        $this->assertTrue(empty($e[$d->l1->id]->defaultra));
        $this->assertNotEmpty($e[$d->l1->id]->defaultlln);
    }

    public function test_saving_unchanged_default_records_nothing(): void {
        $d = $this->setup_data();
        $this->setAdminUser();
        declaration_defaults::save($d->ctxc, 0, $this->values(0, 1, '', 'Glossary'));
        $this->setUser($d->teacher);
        declarations::save($d->a1, [$d->l2->id => ['ra' => false, 'radetails' => '', 'lln' => true, 'llndetails' => 'Glossary']]);
        $this->assertNull(declarations::get((int) $d->a1->id, (int) $d->l2->id));
        declarations::save($d->a1, [$d->l2->id => ['ra' => true, 'radetails' => 'Reader', 'lln' => null, 'llndetails' => '']]);
        $record = declarations::get((int) $d->a1->id, (int) $d->l2->id);
        $this->assertSame('Reader', $record->radetails);
        $this->assertSame('', (string) $record->rasource);
        $this->assertNull($record->lln);
    }

    public function test_grading_freezes_defaults(): void {
        $d = $this->setup_data();
        $this->setAdminUser();
        declaration_defaults::save($d->ctxa, 0, $this->values(0, null, '', '', 'Enrolment interview'));
        declaration_defaults::save($d->ctxc, 0, $this->values(null, 1, '', 'Glossary provided'));

        $this->setUser($d->teacher);
        $assign = new \assign(\context_module::instance($d->a2->id), $d->a2, $d->course);
        $grade = $assign->get_user_grade($d->l3->id, true);
        $grade->grade = 80;
        $assign->update_grade($grade);

        $record = declarations::get((int) $d->a2->id, (int) $d->l3->id);
        $this->assertNotNull($record);
        $this->assertSame(0, (int) $record->ra);
        $this->assertSame(1, (int) $record->lln);
        $this->assertStringContainsString('Category default', $record->rasource);
        $this->assertStringContainsString('Course default', $record->llnsource);

        // A later change to the default leaves the graded learner as they were, and moves everyone else.
        $this->setAdminUser();
        declaration_defaults::save($d->ctxc, 0, $this->values(null, 0, '', '', 'Revised'));
        $e = $this->effective($d->a2);
        $this->assertSame(1, (int) $e[$d->l3->id]->lln);
        $this->assertTrue(empty($e[$d->l3->id]->defaultlln));
        $this->assertSame(0, (int) $e[$d->l1->id]->lln);
        $this->assertStringContainsString('LLN from Course default', declarations::recorded_text($e[$d->l3->id]));
    }

    public function test_import(): void {
        $d = $this->setup_data();
        $this->setAdminUser();
        $outsider = $this->getDataGenerator()->create_user(['email' => 'outsider@example.com']);
        $csv = "email,ra,radetails,lln,llndetails,basis\n"
            . "l1@example.com,,,yes,ACSF level 2 reading,Pre-training review\n"
            . "outsider@example.com,no,,,,x\n"
            . "nobody@example.com,no,,,,x\n"
            . "l3@example.com,maybe,,,,x\n"
            . "l3@example.com,yes,,,,x\n";
        $result = declaration_defaults_import::run(
            $d->ctxa,
            $csv,
            'comma',
            'UTF-8',
            declaration_defaults::get_learners($d->ctxa)
        );
        $this->assertSame(1, $result->saved);
        $this->assertCount(4, $result->errors);
        $this->assertNotNull(declaration_defaults::get((int) $d->ctxa->id, (int) $d->l1->id));
        $this->assertNull(declaration_defaults::get((int) $d->ctxa->id, (int) $outsider->id));
        $this->assertSame(1, declaration_defaults_import::parse_answer('Y'));
        $this->assertSame(0, declaration_defaults_import::parse_answer('false'));
        $this->assertNull(declaration_defaults_import::parse_answer(''));
        $this->assertFalse(declaration_defaults_import::parse_answer('maybe'));

        // A file without a username, email or idnumber column is refused.
        $result = declaration_defaults_import::run(
            $d->ctxa,
            "user,ra\nl1@example.com,yes\n",
            'comma',
            'UTF-8',
            declaration_defaults::get_learners($d->ctxa)
        );
        $this->assertSame(0, $result->saved);
        $this->assertSame([1 => get_string('ddefimportnousercolumn', 'report_evidencereporter')], $result->errors);
    }

    public function test_template(): void {
        $d = $this->setup_data();
        $this->setAdminUser();
        $rows = declaration_defaults_import::template_rows();
        $this->assertSame(declaration_defaults_import::COLUMNS, $rows[0]);
        $this->assertCount(2, $rows);
        $this->assertStringContainsString('DELETE THIS ROW', $rows[1][5]);

        // The template imported as downloaded: the example row is refused with a clear reason, nothing is saved.
        $csv = implode("\n", array_map(fn($row) => implode(',', array_map(fn($c) => '"' . $c . '"', $row)), $rows)) . "\n";
        $result = declaration_defaults_import::run(
            $d->ctxc,
            $csv,
            'comma',
            'UTF-8',
            declaration_defaults::get_learners($d->ctxc)
        );
        $this->assertSame(0, $result->saved);
        $this->assertSame([2 => get_string('ddefimportexample', 'report_evidencereporter')], $result->errors);

        // With the example row replaced by a real one, it imports.
        $rows[1] = [$d->l2->username, 'no', '', 'yes', 'Glossary provided', 'Pre-training review'];
        $csv = implode("\n", array_map(fn($row) => implode(',', $row), $rows)) . "\n";
        $result = declaration_defaults_import::run(
            $d->ctxc,
            $csv,
            'comma',
            'UTF-8',
            declaration_defaults::get_learners($d->ctxc)
        );
        $this->assertSame(1, $result->saved);
    }

    public function test_validate_and_remove(): void {
        $d = $this->setup_data();
        $this->setAdminUser();
        $errors = declaration_defaults::validate($this->values(1, null, '', '', ''));
        $this->assertArrayHasKey('radetails', $errors);
        $this->assertArrayHasKey('basis', $errors);
        $this->assertSame([], declaration_defaults::validate($this->values(null, null, '', '', '')));

        declaration_defaults::save($d->ctxc, 0, $this->values(0, 0));
        $this->assertFalse(declaration_defaults::save($d->ctxc, 0, $this->values(0, 0)));
        // Neither set: removed.
        $this->assertTrue(declaration_defaults::save($d->ctxc, 0, $this->values(null, null)));
        $this->assertNull(declaration_defaults::get((int) $d->ctxc->id, 0));
    }

    public function test_course_deleted_removes_defaults(): void {
        $d = $this->setup_data();
        $this->setAdminUser();
        declaration_defaults::save($d->ctxc, 0, $this->values(0, 0));
        $contextid = (int) $d->ctxc->id;
        delete_course($d->course, false);
        $this->assertSame([], declaration_defaults::get_for_context($contextid));
    }

    public function test_capability(): void {
        $d = $this->setup_data();
        $this->assertTrue(has_capability('report/evidencereporter:managedefaults', $d->ctxc, $d->teacher));
        $this->assertFalse(has_capability('report/evidencereporter:managedefaults', $d->ctxa, $d->teacher));
    }
}
