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

use core_competency\api;
use core_competency\course_competency;
use core_competency\course_module_competency;

#[\PHPUnit\Framework\Attributes\CoversClass(rule_outcomes::class)]
/**
 * Tests for setting course and activity competency rules to Do nothing.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\rule_outcomes
 */
final class rule_outcomes_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        $this->setAdminUser();
    }

    /**
     * A category with two courses, each with a competency and an activity linked to it, as Moodle makes them.
     *
     * @return array [category, course1, course2, outside course]
     */
    private function setup_courses(): array {
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $framework = $cgen->create_framework();
        $category = $gen->create_category();
        $sub = $gen->create_category(['parent' => $category->id]);
        $courses = [$gen->create_course(['category' => $category->id]), $gen->create_course(['category' => $sub->id]),
            $gen->create_course()];
        foreach ($courses as $course) {
            $competency = $cgen->create_competency(['competencyframeworkid' => $framework->get('id')]);
            api::add_competency_to_course($course->id, $competency->get('id'));
            $page = $gen->create_module('page', ['course' => $course->id]);
            api::add_competency_to_course_module($page->cmid, $competency->get('id'));
        }
        return array_merge([$category], $courses);
    }

    /**
     * Moodle makes links Attach evidence; setting a category changes its courses (subcategories too) and no others.
     */
    public function test_set_category(): void {
        global $DB;
        [$category, $c1, $c2, $outside] = $this->setup_courses();
        $this->assertEquals(3, $DB->count_records('competency_coursecomp', ['ruleoutcome' => course_competency::OUTCOME_EVIDENCE]));

        $context = \context_coursecat::instance($category->id);
        $courseids = rule_outcomes::courses($context);
        sort($courseids);
        $this->assertSame([(int) $c1->id, (int) $c2->id], $courseids);
        $this->assertSame(2, rule_outcomes::counts($courseids)['course'][course_competency::OUTCOME_EVIDENCE]);
        $this->assertSame(2, rule_outcomes::counts($courseids)['activity'][course_module_competency::OUTCOME_EVIDENCE]);

        $changed = rule_outcomes::set_none($courseids, false);
        $this->assertSame(2, $changed->course);
        $this->assertSame(0, $changed->activity);
        $this->assertSame(2, rule_outcomes::counts($courseids)['activity'][course_module_competency::OUTCOME_EVIDENCE]);
        $changed = rule_outcomes::set_none($courseids, true);
        $this->assertSame(0, $changed->course);
        $this->assertSame(2, $changed->activity);
        $this->assertSame(0, rule_outcomes::counts($courseids)['course'][course_competency::OUTCOME_EVIDENCE]);
        $this->assertSame(1, $DB->get_field('competency_coursecomp', 'ruleoutcome', ['courseid' => $outside->id]) * 1);
        $this->assertEquals(
            course_competency::OUTCOME_NONE,
            course_competency::get_record(['courseid' => $c1->id])->get('ruleoutcome')
        );

        // Without the capability, no courses.
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame([], rule_outcomes::courses($context));
        $this->assertFalse(rule_outcomes::can_manage($context));
    }

    /**
     * New links are set to Do nothing by the task; older links, and ones changed on purpose, are left alone.
     */
    public function test_new_links(): void {
        global $DB;
        set_config('newrulesfrom', time() + 1000, 'report_evidencereporter');
        $this->setup_courses();
        $result = rule_outcomes::apply_new();
        $this->assertSame(0, $result->course, 'Made before the setting was turned on');

        set_config('newrulesfrom', 0, 'report_evidencereporter');
        // One link set to Attach evidence on purpose after it was made.
        $record = $DB->get_record_sql('SELECT * FROM {competency_coursecomp}', [], IGNORE_MULTIPLE);
        $DB->set_field('competency_coursecomp', 'timemodified', $record->timecreated + 10, ['id' => $record->id]);

        set_config('newrules', rule_outcomes::NEW_COURSE, 'report_evidencereporter');
        $result = rule_outcomes::apply_new();
        $this->assertSame(2, $result->course);
        $this->assertSame(0, $result->activity);
        $this->assertEquals(
            course_competency::OUTCOME_EVIDENCE,
            $DB->get_field('competency_coursecomp', 'ruleoutcome', ['id' => $record->id])
        );

        set_config('newrules', rule_outcomes::NEW_ALL, 'report_evidencereporter');
        $result = rule_outcomes::apply_new();
        $this->assertSame(0, $result->course, 'Changed ones now have timemodified past timecreated');
        $this->assertSame(3, $result->activity);

        set_config('newrules', rule_outcomes::NEW_OFF, 'report_evidencereporter');
        $this->setup_courses();
        $this->assertSame(0, rule_outcomes::apply_new()->activity);

        // The task runs.
        set_config('newrules', rule_outcomes::NEW_ALL, 'report_evidencereporter');
        ob_start();
        (new \report_evidencereporter\task\new_rules())->execute();
        ob_end_clean();
        $this->assertSame(0, $DB->count_records('competency_modulecomp', ['ruleoutcome' => course_competency::OUTCOME_EVIDENCE]));
    }
}
