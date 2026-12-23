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
require_once($CFG->dirroot . '/mod/assign/locallib.php');

/**
 * Rubric and marking guide results for assignments, in the attempt record.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\advanced_grading
 */
#[\PHPUnit\Framework\Attributes\CoversClass(advanced_grading::class)]
final class advanced_grading_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    protected $course;
    /** @var \assign The assignment. */
    protected $assign;
    /** @var \gradingform_controller Its rubric or marking guide. */
    protected $controller;
    /** @var \stdClass Marker. */
    protected $asha;
    /** @var \stdClass[] Learners. */
    protected $learners = [];

    /**
     * An assignment marked with a rubric or marking guide, and two learners in a group.
     *
     * @param string $method rubric or guide
     * @param array $settings
     */
    protected function build(string $method, array $settings = []): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->asha = $gen->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Asha', 'lastname' => 'Assessor']);
        $group = $gen->create_group(['courseid' => $this->course->id]);
        foreach (['Ellie', 'Finn'] as $name) {
            $learner = $gen->create_and_enrol($this->course, 'student', ['firstname' => $name, 'lastname' => 'Learner']);
            groups_add_member($group->id, $learner->id);
            $this->learners[] = $learner;
        }
        $module = $gen->create_module('assign', $settings + ['course' => $this->course->id, 'grade' => 100,
            'submissiondrafts' => 0, 'assignsubmission_onlinetext_enabled' => 1]);
        $context = \context_module::instance($module->cmid);
        $generator = $gen->get_plugin_generator('gradingform_' . $method);
        $this->controller = $method === 'rubric'
            ? $generator->get_test_rubric($context, 'mod_assign', 'submissions')
            : $generator->get_test_guide($context, 'mod_assign', 'submissions');
        $this->assign = new \assign($context, null, null);
        $this->submit($this->learners[0]);
        $this->setUser($this->asha);
    }

    /**
     * Hand in some work.
     *
     * @param \stdClass $learner
     */
    protected function submit(\stdClass $learner): void {
        $this->setUser($learner);
        $notices = [];
        $this->assign->save_submission((object) ['userid' => $learner->id, 'onlinetext_editor' => ['itemid' => 0,
            'format' => FORMAT_HTML, 'text' => 'My work']], $notices);
    }

    /**
     * Mark a learner: one value (a level's position, or a score) for each criterion, with a remark.
     *
     * @param \stdClass $learner
     * @param array $values
     * @param string $remark
     * @param array $more
     */
    protected function mark(\stdClass $learner, array $values, string $remark, array $more = []): void {
        $definition = $this->controller->get_definition();
        $rubric = isset($definition->rubric_criteria);
        $criteria = [];
        foreach ($rubric ? $definition->rubric_criteria : $definition->guide_criteria as $id => $criterion) {
            $value = array_shift($values);
            $criteria[$id] = ($rubric ? ['levelid' => array_keys($criterion['levels'])[$value]] : ['score' => $value])
                + ['remark' => $remark, 'remarkformat' => FORMAT_PLAIN];
        }
        $this->assign->save_grade($learner->id, (object) ($more + ['attemptnumber' => -1, 'applytoall' => 0,
            'advancedgrading' => ['criteria' => $criteria]]));
    }

    /**
     * The results shown in a learner's attempt record.
     *
     * @param \stdClass $learner
     * @param int $attempt From 0
     * @param bool $redactstaff
     * @return string
     */
    protected function results(\stdClass $learner, int $attempt = 0, bool $redactstaff = false): string {
        global $DB;
        $gradeid = (int) $DB->get_field('assign_grades', 'id', ['assignment' => $this->assign->get_instance()->id,
            'userid' => $learner->id, 'attemptnumber' => $attempt], MUST_EXIST);
        $user = $this->createMock(evidence_pack::class);
        $user->method('get_identity')->willReturn(new identity($learner, false, false, $redactstaff));
        $method = new \ReflectionMethod(source\assign::class, 'grading_html');
        $method->setAccessible(true);
        return $method->invoke(null, $this->assign->get_context(), $gradeid, multiple_markers::get($gradeid, 0), $user);
    }

    /**
     * A rubric: each criterion, the level chosen, its score and the remark; each attempt keeps its own.
     */
    public function test_rubric_and_attempts(): void {
        $this->build('rubric', ['attemptreopenmethod' => 'manual', 'maxattempts' => -1]);
        $this->mark($this->learners[0], [0, 1], 'First try', ['addattempt' => 1]);
        $this->submit($this->learners[0]);
        $this->setUser($this->asha);
        $this->mark($this->learners[0], [2, 2], 'Much better');
        $definition = $this->controller->get_definition();
        $first = $this->results($this->learners[0], 0);
        $second = $this->results($this->learners[0], 1);
        foreach ($definition->rubric_criteria as $criterion) {
            $this->assertStringContainsString(s($criterion['description']), $first);
        }
        $criterion = reset($definition->rubric_criteria);
        $levels = array_values($criterion['levels']);
        $this->assertStringContainsString(s($levels[0]['definition']), $first);
        $this->assertStringContainsString('First try', $first);
        $this->assertStringNotContainsString('Much better', $first);
        $this->assertStringContainsString(s($levels[2]['definition']), $second);
        $this->assertStringContainsString('Much better', $second);
    }

    /**
     * A marking guide: each criterion's score out of its maximum, and the remark.
     */
    public function test_guide(): void {
        $this->build('guide');
        $this->mark($this->learners[0], [5, 8], 'Clear structure');
        $html = $this->results($this->learners[0]);
        foreach ($this->controller->get_definition()->guide_criteria as $criterion) {
            $this->assertStringContainsString(s($criterion['shortname']), $html);
            $this->assertStringContainsString(' / ' . format_float((float) $criterion['maxscore'], -1), $html);
        }
        $this->assertStringContainsString('Clear structure', $html);
    }

    /**
     * Marked for the whole group: every member has the results.
     */
    public function test_group(): void {
        $this->build('rubric', ['teamsubmission' => 1]);
        $this->mark($this->learners[0], [1, 2], 'Well shared', ['applytoall' => 1]);
        foreach ($this->learners as $learner) {
            $this->assertStringContainsString('Well shared', $this->results($learner), $learner->firstname);
        }
    }

    /**
     * The rubric is changed after marking and marked for an update: the results still show, with a note.
     */
    public function test_changed_after_marking(): void {
        $this->build('rubric');
        $this->mark($this->learners[0], [1, 2], 'Seen on the day');
        $note = s(get_string('gradingchanged', 'report_evidencereporter'));
        $this->assertStringNotContainsString($note, $this->results($this->learners[0]));
        $this->controller->mark_for_regrade();
        $html = $this->results($this->learners[0]);
        $this->assertStringContainsString('Seen on the day', $html);
        $this->assertStringContainsString($note, $html);
    }

    /**
     * Two markers (Moodle 5.2): each one's own results, under their name.
     */
    public function test_two_markers(): void {
        if (!multiple_markers::supported()) {
            $this->markTestSkipped('Needs Moodle 5.2');
        }
        $this->build('rubric', ['markingworkflow' => 1, 'markingallocation' => 1, 'markercount' => 2,
            'multimarkmethod' => 'average', 'multimarkrounding' => 1]);
        $ben = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Ben',
            'lastname' => 'Assessor']);
        $learner = $this->learners[0];
        $this->assign->update_allocated_markers((int) $learner->id, [(int) $this->asha->id, (int) $ben->id]);
        foreach ([[$this->asha, [0, 1], 'Asha thinks not yet'], [$ben, [2, 2], 'Ben thinks yes']] as [$marker, $values, $remark]) {
            $this->setUser($marker);
            $this->mark($learner, $values, $remark);
            $grade = $this->assign->get_user_grade($learner->id, true);
            $grade->grader = $marker->id;
            $this->assign->update_mark($grade, 50, 'readyforreview');
        }
        $this->setAdminUser();
        $html = $this->results($learner);
        foreach (['Asha Assessor', 'Asha thinks not yet', 'Ben Assessor', 'Ben thinks yes'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Asha Assessor', $this->results($learner, 0, true));
    }

    /**
     * No rubric or marking guide: nothing is added.
     */
    public function test_none(): void {
        $this->build('rubric');
        get_grading_manager($this->assign->get_context(), 'mod_assign', 'submissions')->set_active_method('');
        $this->assign->save_grade($this->learners[0]->id, (object) ['attemptnumber' => -1, 'grade' => '80', 'applytoall' => 0]);
        $this->assertSame('', $this->results($this->learners[0]));
    }
}
