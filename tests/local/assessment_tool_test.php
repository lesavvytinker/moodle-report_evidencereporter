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

#[\PHPUnit\Framework\Attributes\CoversClass(assessment_tool::class)]
/**
 * Tests for blank assessment tools for activities other than quizzes.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\assessment_tool
 */
final class assessment_tool_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        $this->setAdminUser();
    }

    /**
     * A course with a unit and two performance criteria in it.
     *
     * @return array [course, pc1 id, pc2 id]
     */
    private function setup_course(): array {
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $framework = $cgen->create_framework(['shortname' => 'Community services']);
        $unit = $cgen->create_competency(['competencyframeworkid' => $framework->get('id'), 'idnumber' => 'CHCLEG003',
            'shortname' => 'Manage legal and ethical compliance']);
        $pc1 = (int) $cgen->create_competency(['competencyframeworkid' => $framework->get('id'), 'idnumber' => 'PC1.1',
            'shortname' => 'Identify legal…', 'description' => '<p>Identify legal requirements</p>',
            'parentid' => $unit->get('id')])->get('id');
        $pc2 = (int) $cgen->create_competency(['competencyframeworkid' => $framework->get('id'), 'idnumber' => 'PC1.2',
            'shortname' => 'Check compliance', 'description' => '', 'parentid' => $unit->get('id')])->get('id');
        $course = $gen->create_course(['fullname' => 'Diploma of Community Services']);
        foreach ([$pc1, $pc2] as $pc) {
            $cgen->create_course_competency(['courseid' => $course->id, 'competencyid' => $pc]);
        }
        return [$course, $pc1, $pc2];
    }

    /**
     * Link an activity to competencies.
     *
     * @param int $cmid
     * @param int[] $competencyids
     */
    private function link(int $cmid, array $competencyids): void {
        $cgen = $this->getDataGenerator()->get_plugin_generator('core_competency');
        foreach ($competencyids as $id) {
            $cgen->create_course_module_competency(['cmid' => $cmid, 'competencyid' => $id]);
        }
    }

    /**
     * An assignment: instructions, submission types, attempts, pass mark, marking guide and the criteria to judge.
     */
    public function test_assignment(): void {
        global $DB, $USER;
        [$course, $pc1, $pc2] = $this->setup_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'name' => 'Case study',
            'intro' => '<p>Read the case and answer the questions.</p>', 'grade' => 100, 'gradepass' => 50,
            'assignsubmission_file_enabled' => 1, 'assignsubmission_file_maxfiles' => 3,
            'assignsubmission_file_maxsizebytes' => 0, 'assignsubmission_onlinetext_enabled' => 0,
            'attemptreopenmethod' => 'untilpass', 'maxattempts' => 2, 'duedate' => time() + WEEKSECS]);
        $cmid = (int) $assign->cmid;
        $this->link($cmid, [$pc1, $pc2]);

        // A marking guide, made ready.
        $areaid = $DB->insert_record('grading_areas', ['contextid' => \context_module::instance($cmid)->id,
            'component' => 'mod_assign', 'areaname' => 'submissions', 'activemethod' => 'guide']);
        $definitionid = $DB->insert_record('grading_definitions', ['areaid' => $areaid, 'method' => 'guide',
            'name' => 'Case study guide', 'description' => '', 'descriptionformat' => FORMAT_HTML, 'status' => 20,
            'timecreated' => time(), 'usercreated' => $USER->id, 'timemodified' => time(), 'usermodified' => $USER->id,
            'timecopied' => 0, 'options' => '{"alwaysshowdefinition":1,"showmarkspercriterionstudents":1}']);
        $DB->insert_record('gradingform_guide_criteria', ['definitionid' => $definitionid, 'sortorder' => 1,
            'shortname' => 'Legislation named', 'description' => '', 'descriptionformat' => FORMAT_HTML,
            'descriptionmarkers' => 'Names the Privacy Act.', 'descriptionmarkersformat' => FORMAT_HTML, 'maxscore' => 10]);

        $tool = new assessor_guide(get_fast_modinfo($course)->get_cm($cmid));
        $html = $tool->build_html();
        $notes = $tool->get_review_notes();

        $this->assertStringContainsString('Read the case and answer the questions.', $html);
        $this->assertStringContainsString('CHCLEG003 Manage legal and ethical compliance', $html);
        $this->assertStringContainsString(get_string('pluginname', 'assignsubmission_file'), $html);
        $this->assertStringContainsString('50.00 / 100.00', $html);
        $this->assertStringContainsString('Marking guide: Case study guide', $html);
        $this->assertStringContainsString('Names the Privacy Act.', $html);
        $this->assertStringContainsString('Criteria assessed', $html);
        $this->assertStringContainsString('PC1.1 Identify legal requirements', $html);
        $this->assertStringContainsString('PC1.2 Check compliance', $html);
        $this->assertStringNotContainsString('PC matrix', $html);
        $this->assertSame(2, substr_count($html, '<tr><td width="20%">'), 'Two attempts allowed, two outcome rows.');
        $this->assertNotContains(get_string('reviewnote_nopassmark', 'report_evidencereporter'), $notes);
        $this->assertNotContains(get_string('reviewnote_nocompetencies', 'report_evidencereporter'), $notes);
        $this->assertContains(get_string('reviewnote_noversion', 'report_evidencereporter'), $notes);

        $pdf = $tool->build_pdf();
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    /**
     * A forum with no competencies and no pass mark: the review notes say so.
     */
    public function test_forum_review_notes(): void {
        [$course] = $this->setup_course();
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id, 'name' => 'Reflection',
            'grade_forum' => 10]);
        $tool = new assessor_guide(get_fast_modinfo($course)->get_cm((int) $forum->cmid));
        $html = $tool->build_html();
        $notes = $tool->get_review_notes();
        $this->assertStringContainsString('Reflection', $html);
        $this->assertContains(get_string('reviewnote_nocompetencies', 'report_evidencereporter'), $notes);
        $this->assertContains(get_string('reviewnote_nopassmark', 'report_evidencereporter'), $notes);
    }

    /**
     * A workshop: the accumulative assessment form's aspects with their maximum scores.
     */
    public function test_workshop_form(): void {
        global $DB;
        [$course, $pc1] = $this->setup_course();
        $workshop = $this->getDataGenerator()->create_module('workshop', ['course' => $course->id, 'name' => 'Peer review',
            'strategy' => 'accumulative']);
        $this->link((int) $workshop->cmid, [$pc1]);
        $DB->insert_record('workshopform_accumulative', ['workshopid' => $workshop->id, 'sort' => 1,
            'description' => 'Uses plain language', 'descriptionformat' => FORMAT_HTML, 'grade' => 5, 'weight' => 1]);
        $html = (new assessor_guide(get_fast_modinfo($course)->get_cm((int) $workshop->cmid)))->build_html();
        $this->assertStringContainsString('Assessment form', $html);
        $this->assertStringContainsString('Uses plain language', $html);
        $this->assertStringContainsString('/ 5', $html);
        $this->assertStringContainsString('PC1.1 Identify legal requirements', $html);
    }
}
