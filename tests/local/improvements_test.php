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

#[\PHPUnit\Framework\Attributes\CoversClass(improvements::class)]
/**
 * Tests for the continuous improvement register.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\improvements
 */
final class improvements_test extends \advanced_testcase {
    /**
     * The register shows its own improvements and validation actions (not strengths) together; closing and reviewing
     * work for both; filters and totals.
     */
    public function test_register(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $colin = $gen->create_user(['firstname' => 'Colin', 'lastname' => 'Builder']);
        $course = $gen->create_course(['shortname' => 'CHCCCS007 T1 2027']);
        $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Assessment 1']);

        // From learner feedback, overdue.
        $feedbackid = improvements::create((object) ['source' => 'feedback', 'cmid' => $assign->cmid,
            'finding' => 'Learners found the case study instructions unclear.', 'action' => 'Rewrite the instructions',
            'ownerid' => $colin->id, 'duedate' => time() - DAYSECS]);
        // A complaint, due later.
        improvements::create((object) ['source' => 'complaint', 'courseid' => $course->id, 'finding' => 'Late results',
            'action' => 'Remind assessors of the 14 days', 'ownerid' => $colin->id, 'duedate' => time() + WEEKSECS]);
        // A pre-use review with an improvement and a strength.
        $reviewid = validation::create_preuse('Pre-use review', (int) $assign->cmid);
        $findingid = validation::add_finding($reviewid, (object) ['type' => 'improvement',
            'finding' => 'Criterion 3.4 not assessed',
            'action' => 'Add an evaluation task', 'ownerid' => $colin->id, 'duedate' => time() + WEEKSECS]);
        validation::add_finding($reviewid, (object) ['type' => 'strength', 'finding' => 'Clear benchmarks']);

        $all = improvements::get_all();
        $this->assertCount(3, $all, 'Strengths are not improvements');
        $bykey = [];
        foreach ($all as $item) {
            $bykey[$item->key] = $item;
        }
        $this->assertSame('preuse', $bykey['v' . $findingid]->source);
        $this->assertStringContainsString('Assessment 1', $bykey['v' . $findingid]->context);
        $this->assertStringContainsString('Assessment 1', $bykey['c' . $feedbackid]->context);
        $this->assertTrue($bykey['c' . $feedbackid]->overdue);
        $this->assertSame(
            ['open' => 3, 'overdue' => 1, 'closed' => 0, 'toreview' => 0, 'effective' => 0, 'noteffective' => 0],
            improvements::totals($all)
        );
        $this->assertCount(1, improvements::filter($all, '', 'complaint'));

        // Close the feedback item and the validation action from the register.
        improvements::close('c' . $feedbackid, 'Instructions rewritten in version 1.1');
        improvements::close('v' . $findingid, 'Evaluation task added');
        $this->assertSame('closed', $DB->get_field(validation::FINDINGS, 'status', ['id' => $findingid]));
        $all = improvements::get_all();
        $this->assertSame(2, improvements::totals($all)['toreview']);

        // Review: one worked, one too early.
        improvements::review('c' . $feedbackid, 'yes', 'Next survey: instructions rated 4.5/5');
        improvements::review('v' . $findingid, 'tooearly', '');
        $totals = improvements::totals(improvements::get_all());
        $this->assertSame(1, $totals['effective']);
        $this->assertSame(1, $totals['toreview'], 'Too early still needs reviewing');
        $this->assertSame('yes', $DB->get_field(improvements::TABLE, 'effective', ['id' => $feedbackid]));

        try {
            improvements::review('c' . $feedbackid, 'maybe', '');
            $this->fail('Unknown effectiveness accepted');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('maybe', $e->getMessage());
        }
    }
}
