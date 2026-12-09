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
use report_evidencereporter\local\sms_export;

#[\PHPUnit\Framework\Attributes\CoversClass(unitresults::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\report_evidencereporter\reportbuilder\local\entities\unitresult::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(sms_export::class)]
/**
 * Tests for the Unit results for SMS data source.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\reportbuilder\datasource\unitresults
 * @covers     \report_evidencereporter\reportbuilder\local\entities\unitresult
 * @covers     \report_evidencereporter\local\sms_export
 */
final class unitresults_test extends core_reportbuilder_testcase {
    /**
     * Reset caches; turn off the RA and LLN hold, which these tests don't use.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('releasehold', 0, 'report_evidencereporter');
        sms_export::reset_cache();
    }

    /**
     * A qualification framework (qualification > units > elements > criteria), a delivery course and an RPL course,
     * and five learners with each kind of result in unit U1.
     *
     * @return array
     */
    private function setup_data(): array {
        global $DB;
        $gen = $this->getDataGenerator();
        /** @var \core_competency_generator $cgen */
        $cgen = $gen->get_plugin_generator('core_competency');

        $scale = $gen->create_scale(['scale' => 'Not yet competent,Competent']);
        $config = json_encode([['scaleid' => $scale->id], ['id' => 2, 'scaledefault' => 1, 'proficient' => 1]]);
        $framework = $cgen->create_framework(['shortname' => 'CHC52025 framework', 'idnumber' => 'FW1',
            'scaleid' => $scale->id, 'scaleconfiguration' => $config]);
        $fid = $framework->get('id');
        $qual = $cgen->create_competency(['competencyframeworkid' => $fid, 'shortname' => 'Diploma', 'idnumber' => 'CHC52025']);
        $units = [];
        foreach (['U1', 'U2'] as $code) {
            $unit = $cgen->create_competency(['competencyframeworkid' => $fid, 'parentid' => $qual->get('id'),
                'shortname' => "Unit {$code}", 'idnumber' => $code]);
            $element = $cgen->create_competency(['competencyframeworkid' => $fid, 'parentid' => $unit->get('id'),
                'shortname' => "{$code} element 1", 'idnumber' => "{$code}.1"]);
            $cgen->create_competency(['competencyframeworkid' => $fid, 'parentid' => $element->get('id'),
                'shortname' => "{$code} PC 1.1", 'idnumber' => "{$code}.1.1"]);
            $units[$code] = $unit;
        }
        $element = $DB->get_record('competency', ['idnumber' => 'U1.1']);

        $course = $gen->create_course(['shortname' => 'U1 T1 2027', 'startdate' => make_timestamp(2027, 2, 1),
            'enddate' => make_timestamp(2027, 6, 30)]);
        $rplcourse = $gen->create_course(['shortname' => 'RPL T1 2027', 'startdate' => make_timestamp(2027, 2, 1)]);
        foreach ([$course, $rplcourse] as $c) {
            $cgen->create_course_competency(['courseid' => $c->id, 'competencyid' => $units['U1']->get('id')]);
        }
        $cgen->create_course_competency(['courseid' => $course->id, 'competencyid' => $element->id]);

        $learners = [];
        foreach (['competent', 'rpl', 'notyet', 'withdrawn', 'continuing'] as $i => $story) {
            $learners[$story] = $gen->create_user(['firstname' => ucfirst($story), 'lastname' => 'Learner',
                'idnumber' => 'S00' . $i]);
            $gen->enrol_user($learners[$story]->id, $story === 'rpl' ? $rplcourse->id : $course->id, 'student');
        }
        $teacher = $gen->create_user(['firstname' => 'Asha', 'lastname' => 'Assessor']);
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');

        $this->setAdminUser();
        $u1 = $units['U1']->get('id');
        \core_competency\api::grade_competency_in_course($course, $learners['competent']->id, $u1, 2);
        \core_competency\api::grade_competency_in_course($rplcourse, $learners['rpl']->id, $u1, 2);
        \core_competency\api::grade_competency_in_course($course, $learners['notyet']->id, $u1, 1);
        // An element rating is not a unit result.
        \core_competency\api::grade_competency_in_course($course, $learners['competent']->id, $element->id, 2);
        // The other two have a user competency in the course, but no rating.
        foreach (['withdrawn', 'continuing'] as $story) {
            \core_competency\user_competency_course::create_relation($learners[$story]->id, $u1, $course->id)->create();
        }
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $learners['withdrawn']->id]);

        return [$learners, $course, $rplcourse, $teacher];
    }

    /**
     * Create a report on this source with the given columns.
     *
     * @param string[] $columns
     * @return int
     */
    private function create_report(array $columns): int {
        /** @var core_reportbuilder_generator $rbgen */
        $rbgen = $this->getDataGenerator()->get_plugin_generator('core_reportbuilder');
        $report = $rbgen->create_report(['name' => 'SMS', 'source' => unitresults::class, 'default' => 0]);
        foreach ($columns as $column) {
            $rbgen->create_column(['reportid' => $report->get('id'), 'uniqueidentifier' => $column]);
        }
        return $report->get('id');
    }

    /**
     * Each learner's unit result, with the AVETMISS codes; RPL courses found by short name.
     */
    public function test_outcomes(): void {
        $this->setup_data();
        set_config('smsrplcourses', 'RPL', 'report_evidencereporter');
        set_config('smsdateformat', 'ddmmyyyy', 'report_evidencereporter');
        sms_export::reset_cache();

        $reportid = $this->create_report(['user:idnumber', 'unitresult:qualificationcode', 'competency:idnumber',
            'unitresult:outcomecode', 'unitresult:outcome', 'unitresult:startdate', 'unitresult:isrpl']);
        $content = array_map('array_values', $this->get_custom_report_content($reportid));
        usort($content, fn($a, $b) => strcmp($a[0], $b[0]));

        $this->assertEquals([
            ['S000', 'CHC52025', 'U1', '20', 'Competency achieved', '01022027', 'No'],
            ['S001', 'CHC52025', 'U1', '51', 'RPL granted', '01022027', 'Yes'],
            ['S002', 'CHC52025', 'U1', '30', 'Competency not achieved', '01022027', 'No'],
            ['S003', 'CHC52025', 'U1', '40', 'Withdrawn', '01022027', 'No'],
            ['S004', 'CHC52025', 'U1', '70', 'Continuing', '01022027', 'No'],
        ], $content);
    }

    /**
     * Result date and rater only once rated; end date falls back to the course end; codes can be changed.
     */
    public function test_dates_rater_and_codes(): void {
        $this->setup_data();
        set_config('smsdateformat', 'ymd', 'report_evidencereporter');
        set_config('reportingstandard', 'custom', 'report_evidencereporter');
        set_config('smscode_competent', 'C', 'report_evidencereporter');
        set_config('smscode_continuing', 'CE', 'report_evidencereporter');

        $reportid = $this->create_report(['user:idnumber', 'unitresult:outcomecode', 'unitresult:resultdate',
            'unitresult:enddate', 'unitresult:ratedby']);
        $content = array_map('array_values', $this->get_custom_report_content($reportid));
        usort($content, fn($a, $b) => strcmp($a[0], $b[0]));

        $today = userdate(time(), '%Y-%m-%d', 99, false, false);
        $this->assertEquals(['S000', 'C', $today, $today, 'Admin User'], $content[0]);
        $this->assertEquals(['S004', 'CE', '', '2027-06-30', ''], $content[4]);
    }

    /**
     * The outcome condition narrows the rows.
     */
    public function test_outcome_condition(): void {
        $this->setup_data();
        set_config('smsrplcourses', 'RPL', 'report_evidencereporter');
        sms_export::reset_cache();
        /** @var core_reportbuilder_generator $rbgen */
        $rbgen = $this->getDataGenerator()->get_plugin_generator('core_reportbuilder');
        $reportid = $this->create_report(['user:idnumber']);
        $rbgen->create_condition(['reportid' => $reportid, 'uniqueidentifier' => 'unitresult:outcome']);
        \core_reportbuilder\manager::get_report_from_id($reportid)->set_condition_values([
            'unitresult:outcome_operator' => \core_reportbuilder\local\filters\select::EQUAL_TO,
            'unitresult:outcome_value' => 'competent',
        ]);
        $this->assertEquals([['S000']], array_map('array_values', $this->get_custom_report_content($reportid)));
    }

    /**
     * A teacher sees only results from their own course; a learner sees only their own.
     */
    public function test_access(): void {
        [$learners, , , $teacher] = $this->setup_data();
        $reportid = $this->create_report(['user:idnumber']);

        $this->setUser($teacher);
        $this->assertCount(4, $this->get_custom_report_content($reportid));

        $this->setUser($learners['rpl']);
        $this->assertEquals([['S001']], array_map('array_values', $this->get_custom_report_content($reportid)));
    }

    /**
     * VET Information Standard: status, reason, assessment type; the outcome code column shows the reason.
     */
    public function test_vet_information_standard(): void {
        global $DB;
        [$learners, $course] = $this->setup_data();
        set_config('smsrplcourses', 'RPL', 'report_evidencereporter');
        set_config('reportingstandard', 'vetis', 'report_evidencereporter');
        sms_export::reset_cache();

        $reportid = $this->create_report(['user:idnumber', 'unitresult:studentstatus', 'unitresult:statusreason',
            'unitresult:assessmenttype', 'unitresult:outcomecode']);
        $sorted = function () use ($reportid): array {
            $content = array_map('array_values', $this->get_custom_report_content($reportid));
            usort($content, fn($a, $b) => strcmp($a[0], $b[0]));
            return $content;
        };
        $this->assertEquals([
            ['S000', 'Concluded', 'Successful completion', 'Standard', 'Successful completion'],
            ['S001', 'Concluded', 'Successful completion', 'Recognition of prior learning', 'Successful completion'],
            ['S002', 'Concluded', 'Unsuccessful completion', 'Standard', 'Unsuccessful completion'],
            ['S003', 'Cancelled', 'Not applicable', 'Standard', 'Not applicable'],
            ['S004', 'Registered', 'Not applicable', 'Standard', 'Not applicable'],
        ], $sorted());

        // Once they've been into the course: commenced, and a withdrawal concludes it.
        foreach (['withdrawn', 'continuing'] as $story) {
            $DB->insert_record('user_lastaccess', (object) ['userid' => $learners[$story]->id, 'courseid' => $course->id,
                'timeaccess' => time()]);
        }
        $content = $sorted();
        $this->assertEquals(['S003', 'Concluded', 'Formal withdrawal', 'Standard', 'Formal withdrawal'], $content[3]);
        $this->assertEquals(['S004', 'Commenced', 'Not applicable', 'Standard', 'Not applicable'], $content[4]);
    }

    /**
     * Results dated before the transition date keep their AVETMISS codes.
     */
    public function test_transition_date(): void {
        $this->setup_data();
        set_config('reportingstandard', 'vetis', 'report_evidencereporter');
        set_config('vetisfrom', date('Y-m-d', time() + 2 * DAYSECS), 'report_evidencereporter');

        $reportid = $this->create_report(['user:idnumber', 'unitresult:outcomecode']);
        $content = array_map('array_values', $this->get_custom_report_content($reportid));
        usort($content, fn($a, $b) => strcmp($a[0], $b[0]));
        $this->assertEquals(['S000', '20'], $content[0]);
        // Not rated yet: no result date, so the new standard.
        $this->assertEquals(['S004', 'Not applicable'], $content[4]);

        set_config('vetisfrom', date('Y-m-d', time() - 2 * DAYSECS), 'report_evidencereporter');
        $content = array_map('array_values', $this->get_custom_report_content($reportid));
        usort($content, fn($a, $b) => strcmp($a[0], $b[0]));
        $this->assertEquals(['S000', 'Successful completion'], $content[0]);
    }

    /**
     * Without the Australian VET profile, the SMS code columns aren't offered.
     */
    public function test_not_vet(): void {
        $this->setup_data();
        set_config('profile', 'highered', 'report_evidencereporter');
        $this->assertFalse(sms_export::is_enabled());

        /** @var core_reportbuilder_generator $rbgen */
        $rbgen = $this->getDataGenerator()->get_plugin_generator('core_reportbuilder');
        $report = $rbgen->create_report(['name' => 'HE', 'source' => unitresults::class, 'default' => 1]);
        $columns = array_map(
            fn($c) => $c->get('uniqueidentifier'),
            \core_reportbuilder\local\models\column::get_records(['reportid' => $report->get('id')])
        );
        $this->assertContains('unitresult:outcome', $columns);
        $this->assertNotContains('unitresult:outcomecode', $columns);
        $this->assertNotContains('unitresult:studentstatus', $columns);
    }

    /**
     * Stress test the data source.
     */
    public function test_stress_datasource(): void {
        if (!PHPUNIT_LONGTEST) {
            $this->markTestSkipped('PHPUNIT_LONGTEST is not defined');
        }
        $this->setup_data();
        $this->datasource_stress_test_columns(unitresults::class);
        $this->datasource_stress_test_columns_aggregation(unitresults::class);
        $this->datasource_stress_test_conditions(unitresults::class, 'competency:idnumber');
    }
}
