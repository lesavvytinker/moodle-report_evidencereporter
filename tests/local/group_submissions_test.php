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

#[\PHPUnit\Framework\Attributes\CoversClass(group_submissions::class)]
/**
 * Tests for group assignments: the group's work, name and members in each learner's evidence, redaction, learners who
 * changed group, and archives made before group work was included.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\group_submissions
 */
final class group_submissions_test extends \advanced_testcase {
    use \mod_assign_test_generator;

    /**
     * A group assignment linked to a unit: Mark and Bella are in Group 1 with their assessor, Cara in Group 2. Bella
     * submits a file and online text for Group 1, and the group is graded.
     *
     * @return \stdClass
     */
    private function setup_data(): \stdClass {
        global $DB;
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
        $d->asha = $gen->create_and_enrol($d->course, 'editingteacher', ['firstname' => 'Asha', 'lastname' => 'Assessor']);
        $d->mark = $gen->create_and_enrol($d->course, 'student', ['firstname' => 'Mark', 'lastname' => 'Mason',
            'username' => 'mmason']);
        $d->bella = $gen->create_and_enrol($d->course, 'student', ['firstname' => 'Bella', 'lastname' => 'Bright',
            'username' => 'bbright']);
        $d->cara = $gen->create_and_enrol($d->course, 'student', ['firstname' => 'Cara', 'lastname' => 'Cole']);
        $d->group = $gen->create_group(['courseid' => $d->course->id, 'name' => 'Group 1']);
        $d->group2 = $gen->create_group(['courseid' => $d->course->id, 'name' => 'Group 2']);
        $grouping = $gen->create_grouping(['courseid' => $d->course->id, 'name' => 'Project groups']);
        foreach ([$d->group, $d->group2] as $group) {
            $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $group->id]);
        }
        foreach ([[$d->group, $d->mark], [$d->group, $d->bella], [$d->group, $d->asha], [$d->group2, $d->cara]] as [$g, $u]) {
            groups_add_member($g, $u);
        }
        $d->assign = $this->create_instance($d->course, ['name' => 'Group project', 'teamsubmission' => 1, 'submissiondrafts' => 0,
            'teamsubmissiongroupingid' => $grouping->id, 'assignsubmission_file_enabled' => 1,
            'assignsubmission_file_maxfiles' => 2, 'assignsubmission_file_maxsizebytes' => 100000,
            'assignsubmission_onlinetext_enabled' => 1, 'assignfeedback_comments_enabled' => 1]);
        $d->cmid = (int) $d->assign->get_course_module()->id;
        $cgen->create_course_module_competency(['cmid' => $d->cmid, 'competencyid' => $d->unit->get('id')]);

        $this->setUser($d->bella);
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string(['contextid' => \context_user::instance($d->bella->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid, 'filepath' => '/',
            'filename' => 'bella_bright_report.txt'], 'The report');
        $notices = [];
        $d->assign->save_submission((object) ['files_filemanager' => $draftid, 'onlinetext_editor' => [
            'itemid' => file_get_unused_draft_itemid(), 'format' => FORMAT_HTML,
            'text' => '<p>Bella wrote the plan and Mark will mark the map.</p>']], $notices);
        $this->setUser($d->asha);
        foreach ([$d->mark, $d->bella] as $learner) {
            $d->assign->testable_apply_grade_to_user((object) ['grade' => 80, 'assignfeedbackcomments_editor' => [
                'text' => 'Good work', 'format' => FORMAT_HTML]], $learner->id, 0);
        }
        $this->setAdminUser();
        attempts::reset_cache();
        return $d;
    }

    /**
     * The PC matrix's results are in each member's attempt record: Not yet as well as Met, with the comment.
     */
    public function test_pcmatrix_in_attempt_record(): void {
        if (!class_exists('\\assignfeedback_pcmatrix\\local\\matrix')) {
            $this->markTestSkipped('Needs the PC matrix plugin');
        }
        global $DB;
        $d = $this->setup_data();
        $d->assign->get_feedback_plugin_by_type('pcmatrix')->enable();
        $this->setUser($d->asha);
        $pc = (int) $d->unit->get('id');
        $d->assign->save_grade($d->mark->id, (object) ['attemptnumber' => 0, 'grade' => '80', 'applytoall' => 1,
            'assignfeedbackcomments_editor' => ['text' => 'Good work', 'format' => FORMAT_HTML],
            'pcm_status' => [$pc => 2], 'pcm_files' => [$pc => ['bella_bright_report.txt']],
            'pcm_comment' => [$pc => 'Budget missing']]);
        $this->setAdminUser();
        $method = new \ReflectionMethod(source\assign::class, 'other_feedback_content');
        foreach ([$d->mark, $d->bella] as $learner) {
            $gradeid = (int) $DB->get_field('assign_grades', 'id', ['userid' => $learner->id,
                'assignment' => $d->assign->get_instance()->id]);
            $pack = new evidence_pack((int) $learner->id, scope::for_unit((int) $learner->id, $pc));
            $html = $method->invoke(null, $d->assign, $gradeid, $pack);
            $this->assertStringContainsString('Not yet', $html);
            $this->assertStringContainsString('Budget missing', $html);
            $this->assertStringContainsString('bella_bright_report.txt', $html);
        }
    }

    /**
     * A learner's evidence pack for the unit: file name => contents.
     *
     * @param \stdClass $d
     * @param \stdClass $learner
     * @param array $redact
     * @return string[]
     */
    private function pack(\stdClass $d, \stdClass $learner, array $redact = []): array {
        attempts::reset_cache();
        $scope = scope::for_unit((int) $learner->id, (int) $d->unit->get('id'));
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open((new evidence_pack((int) $learner->id, $scope, true, $redact))->build()));
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[basename($zip->getNameIndex($i))] = $zip->getFromIndex($i);
        }
        $zip->close();
        return $files;
    }

    /**
     * The group's files and text are in every member's pack, not only the one who submitted.
     */
    public function test_pack(): void {
        $d = $this->setup_data();
        foreach ([$d->mark, $d->bella] as $learner) {
            $files = $this->pack($d, $learner);
            $this->assertSame('The report', $files['bella_bright_report.txt'] ?? null);
            $this->assertStringContainsString('Bella wrote the plan', $files['Online text.html'] ?? '');
        }
    }

    /**
     * The group, its grouping and its other learners (not the staff in it), on the summary too.
     */
    public function test_details(): void {
        $d = $this->setup_data();
        $group = group_submissions::get($d->cmid, (int) $d->mark->id, 1);
        $this->assertSame('Group 1 (Project groups)', group_submissions::label($group));
        $this->assertSame('Bella Bright', group_submissions::members_text($group));
        $this->assertSame('', group_submissions::warning($group));
        $this->assertSame('submitted', $group->submission->status);

        $summary = summary::build((int) $d->mark->id, scope::for_unit((int) $d->mark->id, (int) $d->unit->get('id')));
        $attempt = $summary->competencies[0]->attempts[0];
        $this->assertSame('Group 1 (Project groups)', $attempt->group);
        $this->assertSame('Bella Bright', $attempt->groupmembers);
        $this->assertSame('', $attempt->groupwarning);

        // Not a group assignment.
        $single = $this->getDataGenerator()->create_module('assign', ['course' => $d->course->id]);
        $this->assertNull(group_submissions::get((int) $single->cmid, (int) $d->mark->id));
    }

    /**
     * Redacting names covers the learners in the group: in the text, file names and members list. A learner called Mark
     * doesn't redact the word "mark".
     */
    public function test_redaction(): void {
        $d = $this->setup_data();
        $files = $this->pack($d, $d->mark, ['redactname' => 1, 'redactusername' => 1]);
        $this->assertArrayNotHasKey('bella_bright_report.txt', $files);
        $this->assertArrayHasKey('redacted_redacted_report.txt', $files);
        $this->assertStringNotContainsStringIgnoringCase('bella', $files['Online text.html']);

        // As Bella's pack: Mark is the other learner.
        $files = $this->pack($d, $d->bella, ['redactname' => 1]);
        $this->assertStringContainsString('[redacted] will mark the map', $files['Online text.html']);

        $group = group_submissions::get($d->cmid, (int) $d->mark->id, 1);
        $identity = new identity($d->mark, true);
        $this->assertSame((new identity($d->bella))->reference(), group_submissions::members_text($group, $identity));
    }

    /**
     * Moodle only knows who's in a group now: a learner who joined after the work was submitted is flagged, and so is one
     * whose group's submission can't be found.
     */
    public function test_changed_groups(): void {
        global $DB;
        $d = $this->setup_data();
        $DB->set_field('groups_members', 'timeadded', time() + HOURSECS, ['groupid' => $d->group->id,
            'userid' => $d->mark->id]);
        group_submissions::reset_cache();
        $this->assertSame(
            get_string('groupjoinedlate', 'report_evidencereporter'),
            group_submissions::warning(group_submissions::get($d->cmid, (int) $d->mark->id, 1))
        );

        groups_remove_member($d->group, $d->mark);
        groups_add_member($d->group2, $d->mark);
        $files = $this->pack($d, $d->mark);
        $this->assertArrayNotHasKey('bella_bright_report.txt', $files, 'Not Group 2\'s work');
        $group = group_submissions::get($d->cmid, (int) $d->mark->id, 1);
        $this->assertNull($group->submission);
        $this->assertSame(get_string('groupsubmissionmissing', 'report_evidencereporter'), group_submissions::warning($group));
    }

    /**
     * When every learner in the group has to submit, one who has is waiting for the others, not for marking; once they all
     * have, everyone in the group is waiting to be marked, including a learner who joined later.
     */
    public function test_marking_page(): void {
        global $DB;
        $d = $this->setup_data();
        $assign = $this->create_instance($d->course, ['name' => 'All submit', 'teamsubmission' => 1,
            'requireallteammemberssubmit' => 1, 'submissiondrafts' => 1, 'assignsubmission_onlinetext_enabled' => 1]);
        $cm = get_fast_modinfo($d->course)->get_cm($assign->get_course_module()->id);
        $this->setUser($d->bella);
        $notices = [];
        $assign->save_submission((object) ['onlinetext_editor' => ['itemid' => file_get_unused_draft_itemid(),
            'text' => 'Ours', 'format' => FORMAT_HTML]], $notices);
        $assign->submit_for_grading((object) ['userid' => $d->bella->id], $notices);
        $this->setAdminUser();
        $ids = [(int) $d->mark->id, (int) $d->bella->id, (int) $d->cara->id];
        $cells = marking::get_cells($cm, $ids);
        $this->assertSame(marking::STATUS_INPROGRESS, $cells[$d->bella->id]->status);
        $this->assertTrue($cells[$d->bella->id]->groupwaiting);
        $this->assertNotSame(marking::STATUS_TOMARK, $cells[$d->mark->id]->status);

        $this->setUser($d->mark);
        $assign->submit_for_grading((object) ['userid' => $d->mark->id], $notices);
        $this->setAdminUser();
        $new = $this->getDataGenerator()->create_and_enrol($d->course, 'student');
        groups_add_member($d->group, $new);
        $cells = marking::get_cells($cm, array_merge($ids, [(int) $new->id]));
        foreach ([$d->bella, $d->mark, $new] as $learner) {
            $this->assertSame(marking::STATUS_TOMARK, $cells[$learner->id]->status);
            $this->assertFalse($cells[$learner->id]->groupwaiting);
        }
        $this->assertSame(marking::STATUS_NOTSUBMITTED, $cells[$d->cara->id]->status);
    }

    /**
     * The pre-use review warns when nothing shows what each learner in a group did: until there's a note saying how it's
     * judged, or an assessment of the same unit each learner does on their own.
     */
    public function test_individual_contribution(): void {
        $d = $this->setup_data();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $cm = get_fast_modinfo($d->course)->get_cm($d->cmid);
        $facts = tool_review::facts($cm);
        $this->assertFalse($facts['individual']['ok']);
        $this->assertStringContainsString(s($facts['individual']['value']), tool_review::facts_html($facts, 'authenticity'));
        $this->assertContains(
            get_string('reviewnote_noindividual', 'report_evidencereporter'),
            $facts['guidenotes']['items']
        );

        // Another group assignment for the unit doesn't help.
        $group = $gen->create_module('assign', ['course' => $d->course->id, 'teamsubmission' => 1]);
        $cgen->create_course_module_competency(['cmid' => $group->cmid, 'competencyid' => $d->unit->get('id')]);
        $this->assertFalse(group_submissions::individual_evidence($cm)->ok);

        // A note does, and saving the other details without it keeps it.
        tool_details::save($d->cmid, (object) ['toolversion' => '1.0', 'individual' => 'Each learner answers two questions.']);
        tool_details::save($d->cmid, (object) ['toolversion' => '1.1']);
        $facts = tool_review::facts($cm);
        $this->assertTrue($facts['individual']['ok']);
        $this->assertSame('Each learner answers two questions.', $facts['individual']['value']);

        // So does something each learner does on their own.
        tool_details::save($d->cmid, (object) ['toolversion' => '1.1', 'individual' => '']);
        $quiz = $gen->create_module('quiz', ['course' => $d->course->id, 'name' => 'Knowledge quiz']);
        $cgen->create_course_module_competency(['cmid' => $quiz->cmid, 'competencyid' => $d->unit->get('id')]);
        $cm = get_fast_modinfo($d->course)->get_cm($d->cmid);
        $evidence = group_submissions::individual_evidence($cm);
        $this->assertTrue($evidence->ok);
        $this->assertSame([['Knowledge quiz']], array_values($evidence->units));

        // Not for assessments learners do on their own.
        $this->assertArrayNotHasKey('individual', tool_review::facts(get_fast_modinfo($d->course)->get_cm($quiz->cmid)));
    }

    /**
     * Archives made before group work was included: a finished one is flagged and can be made again, an unfinished one has
     * its packs made again, and a flagged one doesn't count when the course is deleted.
     */
    public function test_earlier_archives(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/report/evidencereporter/db/upgradelib.php');
        $d = $this->setup_data();
        $admin = (int) get_admin()->id;
        $done = archives::build((int) $d->course->id);
        $half = archives::build((int) $d->course->id);
        $DB->set_field(archives::TABLE, 'status', archives::BUILDING, ['id' => $half]);
        $other = archives::build((int) $this->getDataGenerator()->create_course()->id);
        $gone = archives::build((int) $this->getDataGenerator()->create_course()->id);
        $DB->set_field(archives::TABLE, 'coursedeleted', time(), ['id' => $gone]);
        report_evidencereporter_flag_group_archives();

        $this->assertEquals(archives::GROUPS_MISSING, archives::get($done)->outdated);
        $this->assertEquals(0, archives::get($half)->outdated);
        $this->assertSame(3, archives::failed($half), 'Every learner is made again');
        $this->assertEquals(0, archives::get($other)->outdated);
        $this->assertEquals(archives::GROUPS_UNKNOWN, archives::get($gone)->outdated);
        archives::run($half);
        $this->assertSame(archives::COMPLETE, archives::get($half)->status);
        $this->assertEquals($half, archives::replacement(archives::get($done))->id);
        $this->assertSame([], archives::courses_to_remake(), 'The newer one makes up for it');

        // On its own, the flagged one isn't enough.
        $DB->delete_records(archives::TABLE, ['id' => $half]);
        $this->assertSame([(int) $d->course->id], archives::courses_to_remake());
        $this->assertSame(1, archives::remake($admin));
        $this->assertSame([], archives::courses_to_remake());
        $this->assertCount(2, archives::get_all((int) $d->course->id), 'The old one is kept');
        $DB->delete_records_select(archives::TABLE, 'courseid = ? AND id <> ?', [$d->course->id, $done]);
        $sink = $this->redirectMessages();
        $manager = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        assign_capability(validation::CAPABILITY, CAP_ALLOW, $role, \context_system::instance());
        role_assign($role, $manager->id, \context_system::instance());
        $this->assertTrue(archives::course_deleted((int) $d->course->id, 'CHC1', true));
        $sink->close();
    }
}
