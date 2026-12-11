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

#[\PHPUnit\Framework\Attributes\CoversClass(reconciliation::class)]
/**
 * Tests for LMS to SMS reconciliation.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\reconciliation
 */
final class reconciliation_test extends \advanced_testcase {
    /**
     * Headings are found from common SMS exports; delimiters and a byte order mark are handled.
     */
    public function test_read_csv(): void {
        $csv = "\xEF\xBB\xBFClient Identifier,Subject Identifier,Outcome Identifier - National,Activity End Date\n"
            . "S001,CHCCCS007,20,15/12/2026\n\nS002,CHCLEG001,\"30 - Not yet competent\",\n";
        [$rows, $columns, $errors] = reconciliation::read_csv($csv);
        $this->assertSame([], $errors);
        $this->assertSame(['learner' => 'Client Identifier', 'unit' => 'Subject Identifier',
            'outcome' => 'Outcome Identifier - National', 'date' => 'Activity End Date'], $columns);
        $this->assertCount(2, $rows);
        $this->assertSame('30 - Not yet competent', $rows[1]->outcome);
        $this->assertSame(4, $rows[1]->line);

        [$rows, , $errors] = reconciliation::read_csv(
            "Student\tUnit\tResult\nS1\tU1\t20\n",
            ['learner' => 'student']
        );
        $this->assertSame([], $errors);
        $this->assertSame('S1', $rows[0]->learner);
        $this->assertSame('U1', $rows[0]->unit);

        // The headings the guidance and template recommend are found without typing them.
        [$rows, $columns, $errors] = reconciliation::read_csv("Learner ID,Unit code,Outcome,Date\nS0001,CHCCCS007,20,\n");
        $this->assertSame([], $errors);
        $this->assertSame(
            ['learner' => 'Learner ID', 'unit' => 'Unit code', 'outcome' => 'Outcome', 'date' => 'Date'],
            $columns
        );

        [, , $errors] = reconciliation::read_csv("Student ID,Unit code\nS1,U1\n");
        $this->assertCount(1, $errors, 'No outcome column');
        [, , $errors] = reconciliation::read_csv("Student ID,Unit code,Outcome\n", ['unit' => 'Module']);
        $this->assertStringContainsString('Module', $errors[0]);
    }

    /**
     * Codes match on their leading code; blank, 70, Registered and Commenced are still in progress.
     */
    public function test_codes(): void {
        $this->resetAfterTest();
        $this->assertTrue(reconciliation::same_code('20 - Competency achieved/pass', '20'));
        $this->assertTrue(reconciliation::same_code(' 51 ', '51'));
        $this->assertFalse(reconciliation::same_code('30', '20'));
        $this->assertFalse(reconciliation::same_code('', '20'));
        $this->assertTrue(reconciliation::is_continuing(''));
        $this->assertTrue(reconciliation::is_continuing('70 - Continuing enrolment'));
        $this->assertTrue(reconciliation::is_continuing('Commenced'));
        $this->assertFalse(reconciliation::is_continuing('20'));
    }

    /**
     * Every kind of difference is found, most serious first, and the run is logged.
     */
    public function test_compare(): void {
        $this->resetAfterTest();
        sms_export::reset_cache();
        $this->setAdminUser();
        set_config('enabled', 1, 'core_competency');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $scale = $gen->create_scale(['scale' => 'Not yet competent,Competent']);
        $config = json_encode([['scaleid' => $scale->id], ['id' => 2, 'scaledefault' => 1, 'proficient' => 1]]);
        $fw = $cgen->create_framework(['scaleid' => $scale->id, 'scaleconfiguration' => $config]);
        $units = [];
        foreach (['CHCCCS007', 'CHCLEG001'] as $code) {
            $units[$code] = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => $code]);
            $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => $code . '.1',
                'parentid' => $units[$code]->get('id')]);
        }
        $category = $gen->create_category();
        $other = $gen->create_category();
        $course = $gen->create_course(['category' => $category->id]);
        $elsewhere = $gen->create_course(['category' => $other->id]);
        foreach ([$course, $elsewhere] as $c) {
            foreach ($units as $unit) {
                $cgen->create_course_competency(['courseid' => $c->id, 'competencyid' => $unit->get('id')]);
            }
        }
        $learners = [];
        foreach (['S001', 'S002', 'S003', 'S004'] as $id) {
            $learners[$id] = $gen->create_and_enrol($course, 'student', ['idnumber' => $id]);
        }
        $rate = fn($c, $id, $code, $grade) => \core_competency\api::grade_competency_in_course(
            $c,
            (int) $learners[$id]->id,
            (int) $units[$code]->get('id'),
            $grade
        );
        $rate($course, 'S001', 'CHCCCS007', 2);
        $rate($course, 'S003', 'CHCCCS007', 2);
        $rate($course, 'S004', 'CHCCCS007', 2);
        $gen->enrol_user($learners['S002']->id, $elsewhere->id, 'student');
        $rate($elsewhere, 'S002', 'CHCLEG001', 2);

        $csv = "Student ID,Unit code,Outcome\n"
            . "S001,CHCCCS007,20 - Competency achieved\n"   // Matches.
            . "S001,CHCLEG001,30\n"                         // Final in the SMS, nothing in Moodle.
            . "S002,CHCCCS007,70\n"                         // In progress in both.
            . "S002,CHCLEG001,20\n"                         // Rated only in a course outside the category.
            . "s003,chcccs 007,30\n"                        // Different (case and spaces don't matter).
            . "S004,CHCLEG001,\n"                           // In progress; S004's CHCCCS007 is missing from the file.
            . "S999,CHCCCS007,20\n"                         // No such learner.
            . "S001,BSBWHS411,20\n";                        // No such unit.
        [$rows] = reconciliation::read_csv($csv);
        $lines = reconciliation::compare($rows, (int) $category->id, 'idnumber');
        $status = [];
        foreach ($lines as $line) {
            $status[$line->learnerkey . ' ' . $line->unitcode] = $line->status;
        }
        $expected = [
            's001 CHCCCS007' => reconciliation::MATCH,
            's001 CHCLEG001' => reconciliation::SMSONLY,
            's002 CHCCCS007' => reconciliation::MATCH,
            's002 CHCLEG001' => reconciliation::SMSONLY,
            's003 CHCCCS007' => reconciliation::DIFFERENT,
            's004 CHCLEG001' => reconciliation::MATCH,
            's999 CHCCCS007' => reconciliation::NOLEARNER,
            's001 BSBWHS411' => reconciliation::NOUNIT,
            's004 CHCCCS007' => reconciliation::NOTINSMS,
        ];
        ksort($expected);
        ksort($status);
        $this->assertSame($expected, $status);
        $this->assertCount(9, $lines);
        $this->assertSame(reconciliation::SMSONLY, $lines[0]->status, 'Most serious first');
        $different = array_values(array_filter($lines, fn($l) => $l->status === reconciliation::DIFFERENT))[0];
        $this->assertSame('20', $different->moodlecode);
        $this->assertSame(sms_export::label('competent'), $different->moodleoutcome);
        $this->assertGreaterThan(0, $different->rated);

        // Every course: S002's CHCLEG001 rating now counts.
        $all = reconciliation::compare($rows, 0, 'idnumber');
        $s002 = array_values(array_filter($all, fn($l) => $l->learnerkey === 's002' && $l->unitcode === 'CHCLEG001'));
        $this->assertSame(reconciliation::MATCH, $s002[0]->status);

        $totals = reconciliation::totals($lines);
        $this->assertSame(2, $totals[reconciliation::SMSONLY]);
        $this->assertSame(3, $totals[reconciliation::MATCH]);
        $id = reconciliation::log_run((int) $category->id, 'results.csv', $csv, $totals);
        $run = reconciliation::get_runs()[0];
        $this->assertEquals($id, $run->id);
        $this->assertSame(hash('sha256', $csv), $run->sha256);
        $this->assertSame(2, json_decode($run->totals, true)[reconciliation::SMSONLY]);
    }

    /**
     * A custom profile field can hold the SMS learner ID.
     */
    public function test_profile_field_match(): void {
        $this->resetAfterTest();
        sms_export::reset_cache();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $gen->create_custom_profile_field(['datatype' => 'text', 'shortname' => 'studentno', 'name' => 'Student number']);
        $gen->create_user(['profile_field_studentno' => 'ST-42']);
        [$rows] = reconciliation::read_csv("Student number,Unit code,Outcome\nst-42,ZZZ999,20\n");
        $lines = reconciliation::compare($rows, 0, 'profile_field_studentno');
        $this->assertSame(reconciliation::NOUNIT, $lines[0]->status, 'Learner found, unit not');
        $this->assertNotSame('', $lines[0]->name);
    }
}
