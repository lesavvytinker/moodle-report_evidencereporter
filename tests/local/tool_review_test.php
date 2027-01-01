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

use stdClass;

#[\PHPUnit\Framework\Attributes\CoversClass(tool_review::class)]
/**
 * Tests for pre-use reviews of assessment tools: the tool's facts, and the review in the validation log.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\tool_review
 * @covers     \report_evidencereporter\local\validation
 */
final class tool_review_test extends \advanced_testcase {
    /**
     * A unit (unit > element > three criteria) in a course, two assignments: Task A linked to criteria 1 and 2, Task B
     * to criterion 2. Criterion 3 isn't covered. Task A has tool details, version 1.0, and a pass mark.
     *
     * @return stdClass
     */
    private function setup_course(): stdClass {
        $this->resetAfterTest();
        set_config('enabled', 1, 'core_competency');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $d = new stdClass();
        $d->course = $gen->create_course(['shortname' => 'CHCCCS007 T1 2027']);
        $fw = $cgen->create_framework(['shortname' => 'U', 'idnumber' => 'U-FW']);
        $d->frameworkid = (int) $fw->get('id');
        $unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'CHCCCS007',
            'shortname' => 'Develop and implement service programs']);
        $element = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'E1',
            'shortname' => 'Element 1', 'parentid' => $unit->get('id')]);
        $d->pcs = [];
        foreach ([1, 2, 3] as $n) {
            $d->pcs[$n] = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => '1.' . $n,
                'shortname' => 'Criterion ' . $n, 'parentid' => $element->get('id')]);
            $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $d->pcs[$n]->get('id')]);
        }
        $d->taska = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Task A', 'grade' => 100,
            'requiresubmissionstatement' => 1, 'maxattempts' => 3]);
        $d->taskb = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Task B', 'grade' => 100]);
        foreach ([[$d->taska, 1], [$d->taska, 2], [$d->taskb, 2]] as [$task, $n]) {
            $cgen->create_course_module_competency(['cmid' => $task->cmid, 'competencyid' => $d->pcs[$n]->get('id')]);
        }
        $item = \grade_item::fetch(['courseid' => $d->course->id, 'itemtype' => 'mod', 'itemmodule' => 'assign',
            'iteminstance' => $d->taska->id, 'itemnumber' => 0]);
        $item->gradepass = 50;
        $item->update();
        tool_details::save((int) $d->taska->cmid, (object) ['toolversion' => '1.0', 'reviewdate' => time(),
            'reviewedby' => 'Colin Builder', 'conditions' => 'In the workplace or a simulated environment.',
            'resources' => '', 'instructions' => 'Mark against the criteria; model answers attached.', 'adjustments' => '']);
        return $d;
    }

    /**
     * The facts come from the tool: what it's linked to, unit coverage, the uncovered criterion, the criterion only it
     * covers, the pass mark, submission statement, attempts and tool details.
     */
    public function test_facts(): void {
        $d = $this->setup_course();
        $this->setAdminUser();
        $cm = get_fast_modinfo($d->course)->get_cm($d->taska->cmid);
        $facts = tool_review::facts($cm);
        $this->assertSame(['1.1 Criterion 1', '1.2 Criterion 2'], $facts['competencies']['items']);
        $this->assertCount(1, $facts['unitcoverage']['items']);
        $this->assertStringContainsString('covers 2 of 3 criteria; the course covers 2', $facts['unitcoverage']['items'][0]);
        $this->assertSame(['1.3 Criterion 3'], $facts['uncovered']['items']);
        $this->assertFalse($facts['uncovered']['ok']);
        $this->assertSame(['1.1 Criterion 1'], $facts['onlysource']['items']);
        $this->assertTrue($facts['gradepass']['ok']);
        $this->assertTrue($facts['statement']['ok']);
        $this->assertSame('3', $facts['attempts']['value']);
        $this->assertSame('1.0', $facts['toolversion']['value']);
        $this->assertTrue($facts['instructions']['ok']);
        $this->assertFalse($facts['resources']['ok']);
        foreach (tool_review::CHECKS as $keys) {
            // Only for group assignments, and assignments with tasks.
            foreach (array_diff($keys, ['individual', 'tasks']) as $key) {
                $this->assertArrayHasKey($key, $facts);
            }
        }

        // Long tool details are shown in full, with their line breaks.
        $long = str_repeat('Learners consult service users and a partner service. ', 10) . "\n\nUp to 3 attempts.";
        tool_details::save((int) $d->taska->cmid, (object) ['toolversion' => '1.0', 'conditions' => $long,
            'instructions' => 'Mark against the criteria.']);
        $facts = tool_review::facts($cm);
        $this->assertStringEndsWith("\n\nUp to 3 attempts.", $facts['conditions']['value']);
        $this->assertGreaterThan(500, strlen($facts['conditions']['value']));

        // Task B: no pass mark, no statement.
        $facts = tool_review::facts(get_fast_modinfo($d->course)->get_cm($d->taskb->cmid));
        $this->assertFalse($facts['gradepass']['ok']);
        $this->assertFalse($facts['statement']['ok']);
        $this->assertSame([], $facts['onlysource']['items']);
    }

    /**
     * A pre-use review: checks to answer, a No needs a reason, finalising keeps the facts and version, the fingerprint
     * matches, and a new tool version shows the review is out of date.
     */
    public function test_preuse_review(): void {
        $d = $this->setup_course();
        $this->setAdminUser();
        $vera = $this->getDataGenerator()->create_user(['firstname' => 'Vera', 'lastname' => 'Validator']);
        $id = validation::create_preuse('Pre-use review: Task A 1.0', (int) $d->taska->cmid);
        $v = validation::get($id);
        $this->assertTrue(validation::is_preuse($v));
        $this->assertSame('1.0', $v->toolversion);
        $this->assertSame([], validation::get_items($v));
        $this->assertSame((int) $d->taska->cmid, (int) validation::get_tool($v)->id);

        validation::add_validator($id, (object) ['userid' => $vera->id]);
        $missing = validation::missing(validation::get($id));
        $this->assertContains(get_string('preusemissingchecks', 'report_evidencereporter', 8), $missing);

        foreach (array_keys(tool_review::CHECKS) as $check) {
            validation::set_check($id, $check, $check === 'validity' ? 'no' : 'yes', '');
        }
        $missing = validation::missing(validation::get($id));
        $this->assertContains(get_string('preusemissingnonotes', 'report_evidencereporter'), $missing);
        $this->assertContains(
            get_string('validationmissingconfirmation', 'report_evidencereporter', 'Vera Validator'),
            $missing
        );
        validation::set_check($id, 'validity', 'no', 'Criterion 3 is not assessed anywhere in the course.');

        // Vera declares her independence and confirms the record herself.
        $this->setUser($vera);
        validation::declare_independence((int) validation::get_validators($id)[0]->id, (object) []);
        validation::confirm((int) validation::get_validators($id)[0]->id);
        $this->setAdminUser();
        $this->assertSame([], validation::missing(validation::get($id)));

        $this->assertSame([], validation::finalise($id));
        $v = validation::get($id);
        $this->assertTrue(validation::is_final($v));
        $this->assertTrue(validation::verify($v));
        $snapshot = json_decode($v->snapshot, true);
        $this->assertSame(['1.3 Criterion 3'], $snapshot['uncovered']['items']);
        $this->assertSame($snapshot, validation::get_facts($v));
        $this->assertFalse(validation::is_stale($v));
        $this->assertSame($id, (int) validation::latest_preuse((int) $d->taska->cmid)->id);
        $this->assertNull(validation::latest_preuse((int) $d->taskb->cmid));

        // The report shows each check with the tool facts kept, and the answer.
        $html = (new validation_report($v))->build_html();
        $this->assertStringContainsString(s(get_string('preusecheck_validity', 'report_evidencereporter')), $html);
        $this->assertStringContainsString('1.3 Criterion 3', $html);
        $this->assertStringContainsString(s('Criterion 3 is not assessed anywhere in the course.'), $html);
        $this->assertStringContainsString($v->contenthash, $html);
        $this->assertStringContainsString('Pre-use review report', (new validation_report($v))->get_filename());

        // Locked.
        try {
            validation::set_check($id, 'validity', 'yes', '');
            $this->fail('A finalised review was changed');
        } catch (\moodle_exception $e) {
            $this->assertSame('validationlocked', $e->errorcode);
        }

        // A new version of the tool: the review no longer covers it. The facts kept don't change.
        $details = tool_details::get((int) $d->taska->cmid);
        $details->toolversion = '1.1';
        tool_details::save((int) $d->taska->cmid, $details);
        $v = validation::get($id);
        $this->assertTrue(validation::is_stale($v));
        $this->assertTrue(validation::verify($v));
    }

    /**
     * The tool's status for summaries: none, then reviewed (date, reviewers, version), then stale after a new version;
     * and the evidence summary lists the course's tools with it, reviewers redacted when staff names are.
     */
    public function test_tool_status_in_summary(): void {
        $d = $this->setup_course();
        $this->setAdminUser();
        $finn = $this->getDataGenerator()->create_and_enrol($d->course, 'student');
        $this->assertSame('none', validation::tool_status((int) $d->taska->cmid)->status);

        $id = validation::create_preuse('Review', (int) $d->taska->cmid);
        validation::add_validator($id, (object) ['userid' => 0, 'name' => 'Vera Validator', 'organisation' => 'Peer RTO',
            'declared' => 1, 'independent' => 1]);
        foreach (array_keys(tool_review::CHECKS) as $check) {
            validation::set_check($id, $check, 'yes', '');
        }
        foreach (validation::get_validators($id) as $validator) {
            validation::confirm((int) $validator->id, 'Signed validation report received');
        }
        $this->assertSame([], validation::finalise($id));
        $status = validation::tool_status((int) $d->taska->cmid);
        $this->assertSame('reviewed', $status->status);
        $this->assertSame('1.0', $status->reviewedversion);
        $this->assertStringContainsString('Vera Validator', $status->line);

        $summary = summary::build((int) $finn->id, $d->frameworkid);
        $tools = [];
        foreach ($summary->tools as $tool) {
            $tools[$tool->activity] = $tool->status;
        }
        $this->assertSame(['Task A' => 'reviewed', 'Task B' => 'none'], $tools);

        $identity = new identity($finn, false, false, true);
        $this->assertStringNotContainsString('Vera Validator', validation::tool_status((int) $d->taska->cmid, $identity)->line);

        $details = tool_details::get((int) $d->taska->cmid);
        $details->toolversion = '2.0';
        tool_details::save((int) $d->taska->cmid, $details);
        $status = validation::tool_status((int) $d->taska->cmid);
        $this->assertSame('stale', $status->status);
        $this->assertStringContainsString('2.0', $status->line);
    }

    /**
     * A validator who can edit the tool's course is warned about.
     */
    public function test_preuse_independence(): void {
        $d = $this->setup_course();
        $this->setAdminUser();
        $colin = $this->getDataGenerator()->create_and_enrol($d->course, 'editingteacher');
        $id = validation::create_preuse('Review', (int) $d->taska->cmid);
        validation::add_validator($id, (object) ['userid' => $colin->id]);
        $warnings = validation::independence_warnings(validation::get($id));
        $this->assertNotEmpty(array_filter($warnings, fn($w) => str_contains($w, fullname($colin))));
    }
}
