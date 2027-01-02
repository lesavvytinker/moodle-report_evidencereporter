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

namespace report_evidencereporter\local;

use core_competency\api;
use core_competency\plan;

#[\PHPUnit\Framework\Attributes\CoversClass(scope::class)]
/**
 * Summaries and packs per learning plan: core plan from a template plus an electives plan.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\scope
 */
final class scope_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        attempts::reset_cache();
        rating::reset_cache();
        feedback_visibility::reset_cache();
    }

    /**
     * A qualification framework: core unit CORE1 (element E1 with PC1.1 and PC1.2), elective ELEC1 and an elective
     * the learner doesn't take (ELEC2). Core plan from a template, electives in a separate plan.
     *
     * @return array framework, student, competencies by idnumber, core plan, electives plan, assignment cmid
     */
    private function setup_data(): array {
        global $DB;
        $gen = $this->getDataGenerator();
        /** @var \core_competency_generator $cgen */
        $cgen = $gen->get_plugin_generator('core_competency');
        /** @var \report_evidencereporter_generator $egen */
        $egen = $gen->get_plugin_generator('report_evidencereporter');

        $framework = $cgen->create_framework(['shortname' => 'Diploma', 'idnumber' => 'DIP']);
        $fid = $framework->get('id');
        $comps = [];
        $comps['CORE1'] = $cgen->create_competency(['competencyframeworkid' => $fid, 'idnumber' => 'CORE1',
            'shortname' => 'Core unit']);
        $comps['CORE1.E1'] = $cgen->create_competency(['competencyframeworkid' => $fid, 'idnumber' => 'CORE1.E1',
            'shortname' => 'Element 1', 'parentid' => $comps['CORE1']->get('id')]);
        foreach (['CORE1.E1.PC1.1', 'CORE1.E1.PC1.2'] as $idnumber) {
            $comps[$idnumber] = $cgen->create_competency(['competencyframeworkid' => $fid, 'idnumber' => $idnumber,
                'shortname' => substr($idnumber, -6), 'parentid' => $comps['CORE1.E1']->get('id')]);
        }
        $comps['ELEC1'] = $cgen->create_competency(['competencyframeworkid' => $fid, 'idnumber' => 'ELEC1',
            'shortname' => 'Elective one']);
        $comps['ELEC2'] = $cgen->create_competency(['competencyframeworkid' => $fid, 'idnumber' => 'ELEC2',
            'shortname' => 'Elective not taken']);

        $student = $gen->create_user();
        $course = $gen->create_course();
        $gen->enrol_user($student->id, $course->id, 'student');
        $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Project']);
        $cgen->create_course_competency(['courseid' => $course->id, 'competencyid' => $comps['CORE1.E1.PC1.1']->get('id')]);
        $cgen->create_course_module_competency(['competencyid' => $comps['CORE1.E1.PC1.1']->get('id'),
            'cmid' => $assign->cmid]);

        $template = $cgen->create_template(['shortname' => 'Diploma core']);
        $cgen->create_template_competency(['templateid' => $template->get('id'), 'competencyid' => $comps['CORE1']->get('id')]);
        $core = $cgen->create_plan(['userid' => $student->id, 'templateid' => $template->get('id'), 'name' => 'Diploma core',
            'status' => plan::STATUS_ACTIVE]);
        $electives = $cgen->create_plan(['userid' => $student->id, 'name' => 'Diploma electives',
            'status' => plan::STATUS_ACTIVE]);
        $cgen->create_plan_competency(['planid' => $electives->get('id'), 'competencyid' => $comps['ELEC1']->get('id')]);

        // Plans are listed by when they changed: the same time for both, however long the setup takes.
        $DB->set_field('competency_plan', 'timemodified', time(), ['userid' => $student->id]);

        // Evidence on a performance criterion, beneath the unit that's in the plan.
        $egen->create_evidence(['userid' => $student->id, 'competencyid' => $comps['CORE1.E1.PC1.1']->get('id'),
            'cmid' => $assign->cmid, 'action' => \core_competency\evidence::ACTION_LOG]);
        return [$framework, $student, $comps, $core, $electives, (int) $assign->cmid];
    }

    /**
     * The default is the learner's active plans together: each planned unit and everything beneath it, grouped by plan.
     */
    public function test_default_active_plans(): void {
        $this->resetAfterTest();
        [, $student, , $core] = $this->setup_data();
        $this->setAdminUser();

        $scope = scope::get_default((int) $student->id, summary::get_frameworks((int) $student->id));
        $this->assertEquals(scope::ACTIVE_PLANS, $scope->type);
        $comps = $scope->get_competencies();
        $this->assertEquals(['CORE1', 'CORE1.E1', 'CORE1.E1.PC1.1', 'CORE1.E1.PC1.2', 'ELEC1'], array_column($comps, 'idnumber'));
        $this->assertEquals([0, 1, 2, 2, 0], array_column($comps, 'depth'));
        $this->assertEquals(['Diploma core', '', '', '', 'Diploma electives'], array_column($comps, 'group'));
        $this->assertEquals(['scope' => 'plans'], $scope->get_params());

        $summary = summary::build((int) $student->id, $scope);
        $pc = $summary->competencies[2];
        $this->assertEquals('CORE1.E1.PC1.1', $pc->idnumber);
        $this->assertCount(1, $pc->evidence);
        $this->assertStringContainsString('Diploma core (Active, from template: Diploma core', implode(' ', $scope->describe()));

        // Options: both plans together, each plan, then the framework.
        $names = array_column($scope->get_options((int) $student->id, summary::get_frameworks((int) $student->id)), 'name');
        $this->assertEquals('Active learning plans', $names[0]);
        $this->assertContains('Learning plan: Diploma core (Active)', $names);
        $this->assertContains('Competency framework: Diploma', $names);

        // One plan chosen from the page.
        $one = scope::from_params((int) $student->id, 'plan', (int) $core->get('id'), 0, []);
        $this->assertEquals(
            ['CORE1', 'CORE1.E1', 'CORE1.E1.PC1.1', 'CORE1.E1.PC1.2'],
            array_column($one->get_competencies(), 'idnumber')
        );
        $this->assertEquals(['', '', '', ''], array_column($one->get_competencies(), 'group'));
    }

    /**
     * Someone else's plan, or a plan the viewer can't see, isn't available.
     */
    public function test_other_learners_plan(): void {
        $this->resetAfterTest();
        [, $student, , $core] = $this->setup_data();
        $other = $this->getDataGenerator()->create_user();
        $this->setAdminUser();
        $this->expectException(\moodle_exception::class);
        scope::from_params((int) $other->id, 'plan', (int) $core->get('id'), 0, []);
    }

    /**
     * Without plans: the framework when there's only one, otherwise the viewer chooses.
     */
    public function test_default_without_plans(): void {
        $this->resetAfterTest();
        [$framework] = $this->setup_data();
        $learner = $this->getDataGenerator()->create_user();
        $this->setAdminUser();
        $one = [$framework->get('id') => (object) ['id' => $framework->get('id')]];
        $this->assertEquals(scope::FRAMEWORK, scope::get_default((int) $learner->id, $one)->type);
        $this->assertNull(scope::get_default((int) $learner->id, $one + [999 => (object) ['id' => 999]]));
        $this->assertNull(scope::get_default((int) $learner->id, []));
    }

    /**
     * A completed plan shows the ratings as they were when it was completed, not later changes.
     */
    public function test_completed_plan_frozen_ratings(): void {
        $this->resetAfterTest();
        [, $student, $comps, $core, $electives] = $this->setup_data();
        $this->setAdminUser();
        $unit = (int) $comps['CORE1']->get('id');

        api::grade_competency_in_plan($core, $unit, 2, 'Signed off');
        api::complete_plan($core->get('id'));
        // Rated again later, outside the plan.
        api::grade_competency((int) $student->id, $unit, 1, 'Re-assessed');

        $core = plan::get_record(['id' => $core->get('id')]);
        $summary = summary::build((int) $student->id, scope::for_plan($core));
        $row = $summary->competencies[0];
        $this->assertEquals('CORE1', $row->idnumber);
        // The test scale is A, B, C: B when the plan was completed, A afterwards.
        $this->assertTrue($row->frozen);
        $this->assertEquals('B', $row->currentrating);
        $live = summary::build((int) $student->id, $comps['CORE1']->get('competencyframeworkid'))->competencies[0];
        $this->assertEquals('A', $live->currentrating);
        $this->assertFalse($live->frozen);
        $this->assertStringContainsString('completed', implode(' ', scope::for_plan($core)->describe()));

        // With the core plan completed, the default is the remaining active plan.
        $default = scope::get_default((int) $student->id, []);
        $this->assertEquals(scope::PLAN, $default->type);
        $this->assertEquals($electives->get('id'), $default->plans[0]->get('id'));
    }

    /**
     * The evidence pack covers the plans: file name, README and summary say so; the attempt is included.
     */
    public function test_pack_for_plans(): void {
        $this->resetAfterTest();
        [, $student] = $this->setup_data();
        $this->setAdminUser();

        $scope = scope::get_default((int) $student->id, []);
        $pack = new evidence_pack((int) $student->id, $scope);
        $this->assertStringContainsString('Active learning plans', $pack->get_filename());
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($pack->build()));
        $readme = $zip->getFromName('README.txt');
        $zip->close();
        $this->assertStringContainsString('Learning plans: Diploma core (Active, from template: Diploma core)', $readme);
        $this->assertStringContainsString('Diploma electives (Active)', $readme);
        $summaryhtml = $pack->get_rendered_html()[0];
        $this->assertStringContainsString('<strong>Diploma electives</strong>', $summaryhtml);
        $this->assertStringNotContainsString('ELEC2', $summaryhtml);
    }

    /**
     * Bulk downloads cover each learner's plans by default; learners without one are listed but not included.
     */
    public function test_bulk_plans(): void {
        global $DB;
        $this->resetAfterTest();
        [, $student] = $this->setup_data();
        $noplan = $this->getDataGenerator()->create_user(['firstname' => 'No', 'lastname' => 'Plan']);
        $cohort = $this->getDataGenerator()->create_cohort();
        cohort_add_member($cohort->id, $student->id);
        cohort_add_member($cohort->id, $noplan->id);
        $this->setAdminUser();

        $file = bulk::build(['sourcetype' => 'cohort', 'sourceid' => $cohort->id, 'frameworkid' => 0,
            'mode' => bulk::MODE_SUMMARIES, 'includefeedback' => 1]);
        $path = make_request_directory() . '/bulk.zip';
        $file->copy_content_to($path);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $index = $zip->getFromName('index.csv');
        $readme = $zip->getFromName('README.txt');
        $zip->close();
        $this->assertStringContainsString('"Not included: no learning plan or evidence"', $index);
        $this->assertStringContainsString('"Included"', $index);
        $this->assertStringContainsString('Covering: Learning plans', $readme);
        $this->assertStringContainsString('Learning plans', $file->get_filename());
        $this->assertNotEmpty($DB->get_records('competency_plan', ['userid' => $student->id]));
    }

    /**
     * One unit from a clustered course: just that unit and everything below it, even though the task covers both.
     */
    public function test_unit_scope(): void {
        $this->resetAfterTest();
        [$framework, $student, $comps, , , $cmid] = $this->setup_data();
        /** @var \core_competency_generator $cgen */
        $cgen = $this->getDataGenerator()->get_plugin_generator('core_competency');
        // The same task also assesses the elective: a cluster.
        $cgen->create_course_module_competency(['competencyid' => $comps['ELEC1']->get('id'), 'cmid' => $cmid]);
        $this->getDataGenerator()->get_plugin_generator('report_evidencereporter')->create_evidence([
            'userid' => $student->id, 'competencyid' => $comps['ELEC1']->get('id'), 'cmid' => $cmid,
            'action' => \core_competency\evidence::ACTION_LOG]);
        $this->setAdminUser();

        $frameworks = summary::get_frameworks((int) $student->id);
        $units = scope::get_units((int) $student->id, $frameworks);
        // Plan units first, then the rest of the framework's top level.
        $this->assertEquals(['CORE1', 'ELEC1', 'ELEC2'], array_values(array_map(fn($u) => $u->idnumber, $units)));

        $core = (int) $comps['CORE1']->get('id');
        $scope = scope::from_params((int) $student->id, scope::UNIT, 0, 0, $frameworks, $core);
        $this->assertEquals(scope::UNIT, $scope->type);
        $this->assertFalse($scope->is_plan());
        $this->assertEquals(['scope' => 'unit', 'competencyid' => $core], $scope->get_params());
        $this->assertEquals([(int) $framework->get('id')], $scope->get_frameworkids());
        $this->assertEquals('CORE1 Core unit', $scope->get_name());
        $this->assertEquals('CORE1', $scope->get_file_label());
        $this->assertEquals(['Unit' => 'CORE1 Core unit', 'Competency framework' => 'Diploma'], $scope->describe());
        $comps = $scope->get_competencies();
        $this->assertEquals(['CORE1', 'CORE1.E1', 'CORE1.E1.PC1.1', 'CORE1.E1.PC1.2'], array_column($comps, 'idnumber'));
        $this->assertEquals([0, 1, 2, 2], array_column($comps, 'depth'));

        $names = array_column($scope->get_options((int) $student->id, $frameworks), 'selected', 'name');
        $this->assertTrue($names['Unit: CORE1 Core unit']);
        $this->assertArrayHasKey('Unit: ELEC2 Elective not taken', $names);

        // The pack covers the shared task for this unit only.
        $pack = new evidence_pack((int) $student->id, $scope);
        $pack->build();
        $html = $pack->get_rendered_html()[0];
        $this->assertStringContainsString('Core unit', $html);
        $this->assertStringContainsString('Project', $html);
        $this->assertStringNotContainsString('Elective one', $html);
        $this->assertStringContainsString('CORE1', $pack->get_filename());

        // A unit from a framework the learner has nothing in isn't available.
        $other = $cgen->create_framework();
        $stranger = $cgen->create_competency(['competencyframeworkid' => $other->get('id')]);
        $this->expectException(\moodle_exception::class);
        scope::from_params((int) $student->id, scope::UNIT, 0, 0, $frameworks, (int) $stranger->get('id'));
    }

    /**
     * When the qualification is the framework's only top-level competency, its children are the units.
     */
    public function test_units_below_single_root(): void {
        $this->resetAfterTest();
        /** @var \core_competency_generator $cgen */
        $cgen = $this->getDataGenerator()->get_plugin_generator('core_competency');
        $framework = $cgen->create_framework();
        $qual = $cgen->create_competency(['competencyframeworkid' => $framework->get('id'), 'idnumber' => 'CUA30120']);
        foreach (['U1', 'U2'] as $idnumber) {
            $cgen->create_competency(['competencyframeworkid' => $framework->get('id'), 'idnumber' => $idnumber,
                'parentid' => $qual->get('id')]);
        }
        $units = scope::framework_units((int) $framework->get('id'));
        $this->assertEquals(['U1', 'U2'], array_values(array_map(fn($u) => $u->idnumber, $units)));
    }

    /**
     * Bulk downloads can cover one unit across a cohort.
     */
    public function test_bulk_unit(): void {
        $this->resetAfterTest();
        [, $student, $comps] = $this->setup_data();
        $cohort = $this->getDataGenerator()->create_cohort();
        cohort_add_member($cohort->id, $student->id);
        $this->setAdminUser();

        $file = bulk::build(['sourcetype' => 'cohort', 'sourceid' => $cohort->id, 'frameworkid' => 0,
            'competencyid' => $comps['CORE1']->get('id'), 'mode' => bulk::MODE_SUMMARIES, 'includefeedback' => 1]);
        $path = make_request_directory() . '/bulk.zip';
        $file->copy_content_to($path);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $readme = $zip->getFromName('README.txt');
        $index = $zip->getFromName('index.csv');
        $zip->close();
        $this->assertStringContainsString('Covering: Unit: CORE1 Core unit', $readme);
        $this->assertStringContainsString('"Included"', $index);
    }

    /**
     * Without a learning plan, the default is the units the learner has evidence in, not every unit in the framework.
     */
    public function test_units_with_evidence_without_plan(): void {
        $this->resetAfterTest();
        [$framework, , $comps, , , $cmid] = $this->setup_data();
        $gen = $this->getDataGenerator();
        // A second framework, so the learner has evidence in two.
        $cgen = $gen->get_plugin_generator('core_competency');
        $other = $cgen->create_framework(['shortname' => 'Short course', 'idnumber' => 'SC']);
        $sc1 = $cgen->create_competency(['competencyframeworkid' => $other->get('id'), 'idnumber' => 'SC1',
            'shortname' => 'Short unit']);
        $cgen->create_competency(['competencyframeworkid' => $other->get('id'), 'idnumber' => 'SC2',
            'shortname' => 'Short unit not taken']);

        $learner = $gen->create_user();
        $egen = $gen->get_plugin_generator('report_evidencereporter');
        $egen->create_evidence(['userid' => $learner->id, 'competencyid' => $comps['CORE1.E1.PC1.1']->get('id'),
            'cmid' => $cmid, 'action' => \core_competency\evidence::ACTION_LOG]);
        $egen->create_evidence(['userid' => $learner->id, 'competencyid' => $sc1->get('id'), 'cmid' => $cmid,
            'action' => \core_competency\evidence::ACTION_LOG]);
        $this->setAdminUser();

        $frameworks = summary::get_frameworks((int) $learner->id);
        $scope = scope::get_default((int) $learner->id, $frameworks);
        $this->assertEquals(scope::WITH_EVIDENCE, $scope->type);
        $this->assertEquals('Units with evidence', $scope->get_name());
        $this->assertEquals(['CORE1', 'SC1'], array_values(array_column($scope->units, 'idnumber')));
        $this->assertEqualsCanonicalizing([(int) $framework->get('id'), (int) $other->get('id')], $scope->get_frameworkids());
        $this->assertEquals(['Covering' => 'Units with evidence', 'Units' => 'CORE1, SC1'], $scope->describe());

        // The unit and everything below it; untaken units are left out. A heading per framework.
        $list = $scope->get_competencies();
        $this->assertEquals(['CORE1', 'CORE1.E1', 'CORE1.E1.PC1.1', 'CORE1.E1.PC1.2', 'SC1'], array_column($list, 'idnumber'));
        $this->assertEquals([0, 1, 2, 2, 0], array_column($list, 'depth'));
        $this->assertEquals('Diploma', $list[0]->group);
        $this->assertEquals('Short course', $list[4]->group);

        $this->assertEquals(['scope' => 'evidence'], $scope->get_params());
        $this->assertEquals(
            scope::WITH_EVIDENCE,
            scope::from_params((int) $learner->id, scope::WITH_EVIDENCE, 0, 0, $frameworks)->type
        );
        $names = array_column($scope->get_options((int) $learner->id, $frameworks), 'selected', 'name');
        $this->assertTrue($names['Units with evidence']);

        $summary = summary::build((int) $learner->id, $scope);
        $this->assertCount(5, $summary->competencies);

        // Profile wording.
        set_config('profile', terms::HIGHER_ED, 'report_evidencereporter');
        $this->assertEquals('Units of study with evidence', $scope->get_name());
    }

    /**
     * Bulk downloads fall back to units with evidence for learners without a plan, so nobody is left out.
     */
    public function test_bulk_without_plans(): void {
        $this->resetAfterTest();
        [, $student, $comps, , , $cmid] = $this->setup_data();
        $gen = $this->getDataGenerator();
        $noplan = $gen->create_user(['firstname' => 'No', 'lastname' => 'Plan']);
        $gen->get_plugin_generator('report_evidencereporter')->create_evidence(['userid' => $noplan->id,
            'competencyid' => $comps['ELEC1']->get('id'), 'cmid' => $cmid, 'action' => \core_competency\evidence::ACTION_LOG]);
        $nothing = $gen->create_user(['firstname' => 'No', 'lastname' => 'Evidence']);
        $cohort = $gen->create_cohort();
        foreach ([$student, $noplan, $nothing] as $user) {
            cohort_add_member($cohort->id, $user->id);
        }
        $this->setAdminUser();

        $file = bulk::build(['sourcetype' => 'cohort', 'sourceid' => $cohort->id, 'frameworkid' => 0,
            'mode' => bulk::MODE_SUMMARIES, 'includefeedback' => 1]);
        $path = make_request_directory() . '/bulk.zip';
        $file->copy_content_to($path);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $csv = preg_split('/\r?\n/', trim($zip->getFromName('index.csv')));
        $rows = array_map(fn($line) => str_getcsv($line, ',', '"', ''), $csv);
        $zip->close();
        $status = array_column($rows, 4, 0);
        $this->assertEquals('Included', $status[fullname($student)]);
        $this->assertEquals('Included', $status['No Plan']);
        $this->assertEquals('Not included: no learning plan or evidence', $status['No Evidence']);
    }

    /**
     * Narrowed to one course: its units (with those above them), only the evidence from it, and its ratings; only
     * courses with evidence are offered.
     */
    public function test_course_filter(): void {
        $this->resetAfterTest();
        [$framework, $student, $comps, $core, , $cmid] = $this->setup_data();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $egen = $gen->get_plugin_generator('report_evidencereporter');
        $first = (int) get_coursemodule_from_id('assign', $cmid)->course;
        // A second course with evidence for the elective, and a third with none.
        $second = $gen->create_course(['fullname' => 'Second course', 'shortname' => 'SECOND']);
        $gen->enrol_user($student->id, $second->id, 'student');
        $assign = $gen->create_module('assign', ['course' => $second->id]);
        $cgen->create_course_competency(['courseid' => $second->id, 'competencyid' => $comps['ELEC1']->get('id')]);
        $cgen->create_course_module_competency(['competencyid' => $comps['ELEC1']->get('id'), 'cmid' => $assign->cmid]);
        $egen->create_evidence(['userid' => $student->id, 'competencyid' => $comps['ELEC1']->get('id'),
            'cmid' => $assign->cmid, 'action' => \core_competency\evidence::ACTION_LOG]);
        $empty = $gen->create_course();
        $gen->enrol_user($student->id, $empty->id, 'student');
        $this->setAdminUser();

        $frameworks = summary::get_frameworks((int) $student->id);
        $scope = scope::for_framework((int) $student->id, (int) $framework->get('id'));
        $courses = $scope->get_courses();
        $this->assertEqualsCanonicalizing([$first, (int) $second->id], array_keys($courses));

        // The first course: the criterion it's linked to and the units above it, and its evidence only.
        $infirst = $scope->with_course($first);
        $this->assertEquals(['CORE1', 'CORE1.E1', 'CORE1.E1.PC1.1'], array_column($infirst->get_competencies(), 'idnumber'));
        $this->assertSame(
            ['scope' => 'framework', 'frameworkid' => (int) $framework->get('id'), 'courseid' => $first],
            $infirst->get_params()
        );
        $this->assertArrayHasKey(get_string('course'), $infirst->describe());
        $selected = array_values(array_filter($infirst->get_options((int) $student->id, $frameworks), fn($o) => $o['selected']));
        $this->assertCount(1, $selected, 'Covering still shows the framework');
        $this->assertSame(['scope' => 'framework', 'frameworkid' => (int) $framework->get('id')], $selected[0]['params']);
        $summary = summary::build((int) $student->id, $infirst);
        $evidence = array_merge(...array_map(fn($comp) => $comp->evidence, $summary->competencies));
        $this->assertCount(1, $evidence);

        // The second: only the elective, and the rating given in that course.
        \core_competency\api::grade_competency_in_course($second, (int) $student->id, $comps['ELEC1']->get('id'), 2);
        $insecond = $scope->with_course((int) $second->id);
        $summary = summary::build((int) $student->id, $insecond);
        $this->assertEquals(['ELEC1'], array_column($summary->competencies, 'idnumber'));
        $this->assertNotEmpty($summary->competencies[0]->evidence);
        $this->assertNotSame('', $summary->competencies[0]->currentrating);
        $this->assertStringContainsString('Second course', $insecond->get_name());
        $this->assertStringEndsWith('SECOND', $insecond->get_file_label());

        // Every course again.
        $this->assertCount(6, $insecond->with_course(0)->get_competencies());
    }
}
