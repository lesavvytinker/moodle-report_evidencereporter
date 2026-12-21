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

/**
 * Tests for checklist items mapped to competencies.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\checklist_mappings
 */
final class checklist_mappings_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        checklist_items::reset_cache();
        if (!checklist_items::is_installed()) {
            $this->markTestSkipped('The Checklist activity (mod_checklist) is not installed.');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * A course with three criteria, and a teacher-marked observation checklist linked to the first two: a heading
     * and three items. The learner has two items ticked Yes (one with a comment) and one No.
     *
     * @return \stdClass
     */
    private function setup_data(): \stdClass {
        global $DB;
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        set_config('enabled', 1, 'core_competency');
        $d = new \stdClass();
        $fw = $cgen->create_framework(['shortname' => 'CHC', 'idnumber' => 'CHC-FW']);
        $d->frameworkid = (int) $fw->get('id');
        $d->pc = [];
        foreach (['1.1', '1.2', '1.3'] as $n) {
            $d->pc[$n] = (int) $cgen->create_competency(['competencyframeworkid' => $fw->get('id'),
                'idnumber' => 'CHCCCS019_PC' . $n, 'shortname' => $n . ' Criterion ' . $n])->get('id');
        }
        $d->course = $gen->create_course(['shortname' => 'CHCCCS019']);
        foreach ($d->pc as $id) {
            $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $id]);
        }
        $d->learner = $gen->create_user(['firstname' => 'Wade', 'lastname' => 'Waiting']);
        $d->assessor = $gen->create_user(['firstname' => 'Asha', 'lastname' => 'Assessor']);
        $gen->enrol_user($d->learner->id, $d->course->id, 'student');
        $gen->enrol_user($d->assessor->id, $d->course->id, 'editingteacher');
        $checklist = $gen->create_module('checklist', ['course' => $d->course->id, 'name' => 'Observation: crisis response',
            'teacheredit' => 1]);
        $d->cmid = (int) $checklist->cmid;
        foreach (['1.1', '1.2'] as $n) {
            $cgen->create_course_module_competency(['competencyid' => $d->pc[$n], 'cmid' => $d->cmid]);
        }
        $d->items = [];
        $position = 1;
        foreach (
            [['Identify the crisis', 2], ['Recognises signs', 0], ['Asks directly about safety', 0],
                ['Seeks advice', 0]] as [$text, $type]
        ) {
            $d->items[$text] = (int) $DB->insert_record('checklist_item', ['checklist' => $checklist->id, 'userid' => 0,
                'displaytext' => $text, 'position' => $position++, 'itemoptional' => $type]);
        }
        $marks = ['Recognises signs' => [1, 'Picked up on the client\'s withdrawal straight away.'],
            'Asks directly about safety' => [1, ''], 'Seeks advice' => [2, 'Didn\'t call the supervisor.']];
        foreach ($marks as $text => [$mark, $comment]) {
            $DB->insert_record('checklist_check', ['item' => $d->items[$text], 'userid' => $d->learner->id,
                'usertimestamp' => 0, 'teachermark' => $mark, 'teachertimestamp' => time(), 'teacherid' => $d->assessor->id]);
            if ($comment !== '') {
                $DB->insert_record('checklist_comment', ['itemid' => $d->items[$text], 'userid' => $d->learner->id,
                    'commentby' => $d->assessor->id, 'text' => $comment]);
            }
        }
        return $d;
    }

    /**
     * Items are numbered without headings; mapping one sets, replaces and clears its competencies; the course's
     * competencies are the options; an item from elsewhere is refused.
     */
    public function test_items_and_mapping(): void {
        $d = $this->setup_data();
        $items = checklist_mappings::items($d->cmid);
        $this->assertCount(4, $items);
        $this->assertTrue($items[$d->items['Identify the crisis']]->isheading);
        $this->assertSame(1, $items[$d->items['Recognises signs']]->number);
        $this->assertSame(3, $items[$d->items['Seeks advice']]->number);

        $options = checklist_mappings::course_options((int) $d->course->id);
        $this->assertSame(array_values($d->pc), array_keys($options));
        $this->assertSame('CHCCCS019_PC1.1 1.1 Criterion 1.1', $options[$d->pc['1.1']]);

        $item = $d->items['Recognises signs'];
        checklist_mappings::set_item($d->cmid, $item, [$d->pc['1.1'], $d->pc['1.2']]);
        $this->assertSame([$d->pc['1.1'], $d->pc['1.2']], checklist_mappings::get_for_cm($d->cmid)[$item]);
        checklist_mappings::set_item($d->cmid, $item, [$d->pc['1.2']]);
        $this->assertSame([$d->pc['1.2']], checklist_mappings::get_for_cm($d->cmid)[$item]);
        checklist_mappings::set_item($d->cmid, $item, []);
        $this->assertSame([], checklist_mappings::get_for_cm($d->cmid));

        $this->expectException(\moodle_exception::class);
        checklist_mappings::set_item($d->cmid, 999999, [$d->pc['1.1']]);
    }

    /**
     * What doesn't add up: an item mapped to a competency the checklist isn't linked to, and a linked competency no
     * item shows. The mapping matrix shows items as "Item n".
     */
    public function test_checks_and_matrix(): void {
        $d = $this->setup_data();
        checklist_mappings::set_item($d->cmid, $d->items['Recognises signs'], [$d->pc['1.1']]);
        checklist_mappings::set_item($d->cmid, $d->items['Asks directly about safety'], [$d->pc['1.1'], $d->pc['1.3']]);
        $checks = checklist_mappings::checks($d->cmid);
        $this->assertSame([$d->pc['1.3'] => [$d->items['Asks directly about safety']]], $checks->notlinked);
        $this->assertSame([$d->pc['1.2']], $checks->unmapped);

        $matrix = checklist_mappings::for_matrix((int) $d->course->id, array_values($d->pc));
        $this->assertSame(['Item 1', 'Item 2'], $matrix[$d->cmid][$d->pc['1.1']]);
        $this->assertSame(['Item 2'], $matrix[$d->cmid][$d->pc['1.3']]);
    }

    /**
     * The learner's mapped items by competency: each with its mark, who marked it and the comment; a competency the
     * checklist isn't linked to is flagged. In the evidence summary and the evidence pack.
     */
    public function test_get_for_user(): void {
        $d = $this->setup_data();
        $this->assertSame([], checklist_mappings::get_competencyids((int) $d->learner->id));
        checklist_mappings::set_item($d->cmid, $d->items['Recognises signs'], [$d->pc['1.1']]);
        checklist_mappings::set_item($d->cmid, $d->items['Seeks advice'], [$d->pc['1.1'], $d->pc['1.3']]);

        $ids = checklist_mappings::get_competencyids((int) $d->learner->id);
        sort($ids);
        $this->assertSame([$d->pc['1.1'], $d->pc['1.3']], $ids);
        $result = checklist_mappings::get_for_user((int) $d->learner->id, [$d->pc['1.1'], $d->pc['1.3']], true);
        [$group] = $result[$d->pc['1.1']];
        $this->assertSame('Observation: crisis response', $group->activity);
        $this->assertFalse($group->notlinked);
        $this->assertCount(2, $group->items);
        [$first, $third] = $group->items;
        $this->assertSame(1, $first->number);
        $this->assertTrue($first->met);
        $this->assertSame(get_string('yes'), $first->mark);
        $this->assertSame('Asha Assessor', $first->markedby);
        $this->assertSame(['Asha Assessor: Picked up on the client\'s withdrawal straight away.'], $first->comments);
        $this->assertSame(3, $third->number);
        $this->assertFalse($third->met);
        [$flagged] = $result[$d->pc['1.3']];
        $this->assertTrue($flagged->notlinked);
        $this->assertNotEmpty($flagged->flags);

        // The summary carries them under each competency.
        $summary = summary::build((int) $d->learner->id, $d->frameworkid);
        $bycomp = [];
        foreach ($summary->competencies as $comp) {
            $bycomp[$comp->idnumber] = $comp;
        }
        $this->assertCount(1, $bycomp['CHCCCS019_PC1.1']->checklistitems);
        $this->assertCount(1, $bycomp['CHCCCS019_PC1.3']->checklistitems);
        $this->assertEmpty(isset($bycomp['CHCCCS019_PC1.2']) ? $bycomp['CHCCCS019_PC1.2']->checklistitems : []);

        // Deleting the checklist removes its mappings.
        course_delete_module($d->cmid);
        $this->assertSame([], checklist_mappings::get_for_cm($d->cmid));
    }
}
