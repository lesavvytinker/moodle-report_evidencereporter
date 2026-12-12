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

namespace report_evidencereporter\reportbuilder\datasource;

use core_reportbuilder_generator;
use core_reportbuilder\tests\core_reportbuilder_testcase;
use report_evidencereporter\local\{progress, sms_export};

#[\PHPUnit\Framework\Attributes\CoversClass(learnerprogress::class)]
/**
 * Tests for the Learner progress data source.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\reportbuilder\datasource\learnerprogress
 * @covers     \report_evidencereporter\reportbuilder\local\entities\progress
 * @covers     \report_evidencereporter\local\progress
 */
final class learnerprogress_test extends core_reportbuilder_testcase {
    /**
     * Four units in a course that started 100 days ago and ends in 100, and learners in different states.
     */
    public function test_statuses(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'core_competency');
        sms_export::reset_cache();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $scale = $gen->create_scale(['scale' => 'Not yet competent,Competent']);
        $config = json_encode([['scaleid' => $scale->id], ['id' => 2, 'scaledefault' => 1, 'proficient' => 1]]);
        $fw = $cgen->create_framework(['scaleid' => $scale->id, 'scaleconfiguration' => $config]);
        $now = time();
        $course = $gen->create_course(['shortname' => 'CHC T1', 'startdate' => $now - 100 * DAYSECS,
            'enddate' => $now + 100 * DAYSECS]);
        $ended = $gen->create_course(['shortname' => 'CHC T0', 'startdate' => $now - 300 * DAYSECS,
            'enddate' => $now - 10 * DAYSECS]);
        $units = [];
        foreach (['U1', 'U2', 'U3', 'U4'] as $code) {
            $units[$code] = (int) $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => $code])
                ->get('id');
            $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => $code . '.1',
                'parentid' => $units[$code]]);
            foreach ([$course, $ended] as $c) {
                $cgen->create_course_competency(['courseid' => $c->id, 'competencyid' => $units[$code]]);
            }
        }
        $noncourse = $gen->create_course(['shortname' => 'No units']);
        sms_export::reset_cache();

        $learners = [];
        foreach (['complete', 'ontrack', 'behind', 'inactive', 'notstarted', 'overdue'] as $name) {
            $learners[$name] = $gen->create_user(['idnumber' => $name]);
            $gen->enrol_user($learners[$name]->id, $name === 'overdue' ? $ended->id : $course->id, 'student');
            $gen->enrol_user($learners[$name]->id, $noncourse->id, 'student');
        }
        $teacher = $gen->create_and_enrol($course, 'editingteacher', ['idnumber' => 'teacher']);
        $rate = function (string $name, array $codes) use ($course, $learners, $units) {
            foreach ($codes as $code) {
                \core_competency\api::grade_competency_in_course($course, $learners[$name]->id, $units[$code], 2);
            }
        };
        $rate('complete', ['U1', 'U2', 'U3', 'U4']);
        $rate('ontrack', ['U1', 'U2']);
        $rate('behind', []);
        $rate('inactive', ['U1', 'U2']);
        // Behind: visited recently, nothing achieved at half way. Inactive: achieved half, but nothing for 60 days.
        $DB->insert_record('user_lastaccess', (object) ['userid' => $learners['behind']->id, 'courseid' => $course->id,
            'timeaccess' => $now - DAYSECS]);
        $DB->execute("UPDATE {competency_evidence} SET timecreated = ? WHERE usercompetencyid IN
            (SELECT id FROM {competency_usercomp} WHERE userid = ?)", [$now - 60 * DAYSECS, $learners['inactive']->id]);
        $DB->execute("UPDATE {user_enrolments} SET timestart = 0");

        /** @var core_reportbuilder_generator $rbgen */
        $rbgen = $gen->get_plugin_generator('core_reportbuilder');
        $report = $rbgen->create_report(['name' => 'Progress', 'source' => learnerprogress::class, 'default' => 0]);
        foreach (
            ['user:idnumber', 'course:shortname', 'progress:status', 'progress:achieved', 'progress:total',
                'progress:percent', 'progress:expected'] as $column
        ) {
            $rbgen->create_column(['reportid' => $report->get('id'), 'uniqueidentifier' => $column]);
        }
        $rows = [];
        foreach ($this->get_custom_report_content($report->get('id')) as $row) {
            $row = array_values($row);
            $rows[$row[0]] = $row;
        }
        $this->assertArrayNotHasKey('teacher', $rows, 'Only learners');
        $this->assertCount(6, $rows, 'One row each; the course without units is left out');
        $status = fn($name) => $rows[$name][2];
        $this->assertSame(get_string('progress_complete', 'report_evidencereporter'), $status('complete'));
        $this->assertSame(get_string('progress_ontrack', 'report_evidencereporter'), $status('ontrack'));
        $this->assertSame(get_string('progress_behind', 'report_evidencereporter'), $status('behind'));
        $this->assertSame(get_string('progress_inactive', 'report_evidencereporter'), $status('inactive'));
        $this->assertSame(get_string('progress_notstarted', 'report_evidencereporter'), $status('notstarted'));
        $this->assertSame(get_string('progress_overdue', 'report_evidencereporter'), $status('overdue'));
        $this->assertSame(['2', '4', '50%'], array_slice($rows['ontrack'], 3, 3));
        $this->assertSame('50%', $rows['ontrack'][6], 'Half way through the course');

        // The status condition.
        $rbgen->create_condition(['reportid' => $report->get('id'), 'uniqueidentifier' => 'progress:status']);
        $instance = \core_reportbuilder\manager::get_report_from_persistent($report);
        $instance->set_condition_values(['progress:status_operator' => \core_reportbuilder\local\filters\select::EQUAL_TO,
            'progress:status_value' => 'behind']);
        $this->assertSame(['behind'], array_map(
            fn($row) => array_values($row)[0],
            $this->get_custom_report_content($report->get('id'))
        ));
        $this->assertSame(progress::STATUSES, array_keys(progress::get_status_options()));
    }

    /**
     * Stress test the data source.
     */
    public function test_stress_datasource(): void {
        if (!PHPUNIT_LONGTEST) {
            $this->markTestSkipped('PHPUNIT_LONGTEST is not defined');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $fw = $cgen->create_framework();
        $unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id')]);
        $course = $gen->create_course();
        $cgen->create_course_competency(['courseid' => $course->id, 'competencyid' => $unit->get('id')]);
        $gen->create_and_enrol($course, 'student');
        sms_export::reset_cache();
        $this->datasource_stress_test_columns(learnerprogress::class);
        $this->datasource_stress_test_columns_aggregation(learnerprogress::class);
        $this->datasource_stress_test_conditions(learnerprogress::class, 'course:shortname');
    }
}
