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
use report_evidencereporter\local\{sms_export, status_log};
use report_evidencereporter\reportbuilder\local\filters\quarter;

#[\PHPUnit\Framework\Attributes\CoversClass(statuschanges::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(quarter::class)]
/**
 * Tests for the Unit status changes data source and the quarter filter.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\reportbuilder\datasource\statuschanges
 * @covers     \report_evidencereporter\reportbuilder\local\entities\statuschange
 * @covers     \report_evidencereporter\reportbuilder\local\filters\quarter
 */
final class statuschanges_test extends core_reportbuilder_testcase {
    /**
     * A learner with a change recorded this quarter and one recorded last quarter.
     *
     * @return int report ID
     */
    private function setup_report(): int {
        global $DB;
        $this->resetAfterTest();
        set_config('releasehold', 0, 'report_evidencereporter');
        set_config('smsdateformat', 'ymd', 'report_evidencereporter');
        sms_export::reset_cache();
        status_log::reset_cache();
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $framework = $cgen->create_framework();
        $fid = $framework->get('id');
        $qual = $cgen->create_competency(['competencyframeworkid' => $fid, 'idnumber' => 'CHC52025']);
        $unit = $cgen->create_competency(['competencyframeworkid' => $fid, 'parentid' => $qual->get('id'), 'idnumber' => 'U1']);
        $course = $gen->create_course(['shortname' => 'U1 T1 2027']);
        $learner = $gen->create_user(['idnumber' => 'S001']);

        [$thisstart] = status_log::quarter_bounds(time());
        [$laststart] = status_log::quarter_bounds(time(), -1);
        $changes = [['commenced', 'notapplicable', $laststart + DAYSECS], ['concluded', 'successful', $thisstart]];
        foreach ($changes as [$status, $reason, $when]) {
            $DB->insert_record(status_log::TABLE, (object) ['userid' => $learner->id, 'courseid' => $course->id,
                'competencyid' => $unit->get('id'), 'status' => $status, 'reason' => $reason, 'isrpl' => 0,
                'activitydate' => $when, 'source' => 'event', 'sourceid' => 0, 'timecreated' => $when]);
        }

        $this->setAdminUser();
        /** @var core_reportbuilder_generator $rbgen */
        $rbgen = $gen->get_plugin_generator('core_reportbuilder');
        $report = $rbgen->create_report(['name' => 'Changes', 'source' => statuschanges::class, 'default' => 0]);
        $columns = ['user:idnumber', 'statuschange:qualificationcode', 'competency:idnumber', 'statuschange:studentstatus',
            'statuschange:statusreason', 'statuschange:assessmenttype'];
        foreach ($columns as $column) {
            $rbgen->create_column(['reportid' => $report->get('id'), 'uniqueidentifier' => $column]);
        }
        $rbgen->create_condition(['reportid' => $report->get('id'), 'uniqueidentifier' => 'statuschange:recordedquarter']);
        return $report->get('id');
    }

    /**
     * Last quarter, this quarter, a chosen quarter, and any.
     */
    public function test_recorded_quarter(): void {
        $reportid = $this->setup_report();
        $report = \core_reportbuilder\manager::get_report_from_id($reportid);
        $content = fn() => array_map('array_values', $this->get_custom_report_content($reportid));

        $report->set_condition_values(['statuschange:recordedquarter_operator' => quarter::PREVIOUS]);
        $this->assertEquals([['S001', 'CHC52025', 'U1', 'Commenced', 'Not applicable', 'Standard']], $content());

        $report->set_condition_values(['statuschange:recordedquarter_operator' => quarter::CURRENT]);
        $this->assertEquals([['S001', 'CHC52025', 'U1', 'Concluded', 'Successful completion', 'Standard']], $content());

        [$laststart] = status_log::quarter_bounds(time(), -1);
        $report->set_condition_values(['statuschange:recordedquarter_operator' => quarter::CHOSEN,
            'statuschange:recordedquarter_value' => $laststart]);
        $this->assertCount(1, $content());

        $report->set_condition_values(['statuschange:recordedquarter_operator' => quarter::ANY]);
        $this->assertCount(2, $content());
    }

    /**
     * Stress test the data source.
     */
    public function test_stress_datasource(): void {
        if (!PHPUNIT_LONGTEST) {
            $this->markTestSkipped('PHPUNIT_LONGTEST is not defined');
        }
        $this->setup_report();
        $this->datasource_stress_test_columns(statuschanges::class);
        $this->datasource_stress_test_columns_aggregation(statuschanges::class);
        $this->datasource_stress_test_conditions(statuschanges::class, 'competency:idnumber');
    }
}
