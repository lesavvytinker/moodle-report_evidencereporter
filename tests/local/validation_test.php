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

#[\PHPUnit\Framework\Attributes\CoversClass(validation::class)]
/**
 * Tests for the validation log.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\validation
 */
final class validation_test extends \advanced_testcase {
    /**
     * A sample of three judgements in one course, two by Asha and one by Ben, with one swapped out.
     *
     * @return array [sampleid, course, asha, ben, itemids (active)]
     */
    private function setup_sample(): array {
        global $DB;
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['shortname' => 'CHCCCS007 T1 2027']);
        $asha = $gen->create_user(['firstname' => 'Asha', 'lastname' => 'Assessor']);
        $ben = $gen->create_user(['firstname' => 'Ben', 'lastname' => 'Assessor']);
        $gen->enrol_user($asha->id, $course->id, 'teacher');
        $gen->enrol_user($ben->id, $course->id, 'teacher');
        $now = time();
        $sampleid = $DB->insert_record(sampling::TABLE, (object) ['name' => 'T1 sample', 'filters' => '{}', 'seed' => 1234,
            'population' => 10, 'populationhash' => sha1('x'), 'createdby' => 2, 'timecreated' => $now,
            'timemodified' => $now]);
        $itemids = [];
        foreach ([[$asha, 0], [$asha, 0], [$ben, 1]] as $i => [$assessor, $removed]) {
            $learner = $gen->create_user();
            $id = $DB->insert_record(sampling::ITEMS, (object) ['sampleid' => $sampleid, 'userid' => $learner->id,
                'competencyid' => 1, 'courseid' => $course->id, 'assessorid' => $assessor->id, 'result' => 'Competent',
                'proficiency' => 1, 'mark' => null, 'judged' => $now, 'groupkey' => '', 'reason' => 'drawn', 'replacesid' => 0,
                'removed' => $removed, 'removedreason' => $removed ? 'Withdrew' : null, 'removedby' => 0, 'timeremoved' => 0,
                'timecreated' => $now]);
            if (!$removed) {
                $itemids[] = (int) $id;
            }
        }
        return [$sampleid, $course, $asha, $ben, $itemids];
    }

    /**
     * Only the sample's active judgements are judged; independence warnings; what's missing.
     */
    public function test_draft_checks(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$sampleid, , $asha, , $itemids] = $this->setup_sample();
        $id = validation::create('T1 validation', $sampleid);
        $validation = validation::get($id);

        $this->assertCount(2, validation::get_items($validation));
        $this->assertContains(
            get_string('validationmissingvalidator', 'report_evidencereporter'),
            validation::missing($validation)
        );

        // Asha assessed two of the sampled judgements, and is the only validator.
        validation::add_validator($id, (object) ['userid' => $asha->id, 'declared' => 1]);
        $warnings = validation::independence_warnings($validation);
        $this->assertStringContainsString('Asha Assessor assessed 2', implode(' ', $warnings));
        $this->assertContains(get_string('validationwarnnoindependent', 'report_evidencereporter'), $warnings);

        // An external, independent validator: Asha's involvement is still noted, but someone wasn't involved.
        validation::add_validator($id, (object) ['userid' => 0, 'name' => 'Iris Independent', 'organisation' => 'Peer RTO',
            'credentials' => 'TAE40122', 'independent' => 1, 'declared' => 0]);
        $warnings = validation::independence_warnings($validation);
        $this->assertNotContains(get_string('validationwarnnoindependent', 'report_evidencereporter'), $warnings);

        $missing = validation::missing($validation);
        $this->assertContains(get_string('validationmissingdeclaration', 'report_evidencereporter', 'Iris Independent'), $missing);
        $this->assertContains(get_string('validationmissingjudgements', 'report_evidencereporter', 2), $missing);

        // Disagreeing needs a reason; an improvement needs an action and an owner.
        validation::set_judgement($id, $itemids[0], 'agree', '');
        validation::set_judgement($id, $itemids[1], 'disagree', '');
        $this->assertContains(
            get_string('validationmissingdisagreecomment', 'report_evidencereporter'),
            validation::missing($validation)
        );
        validation::add_finding($id, (object) ['type' => 'improvement', 'finding' => 'Benchmarks thin', 'action' => '']);
        $this->assertContains(get_string('validationmissingaction', 'report_evidencereporter'), validation::missing($validation));
    }

    /**
     * Finalising locks the record and fingerprints it; actions can still be closed; a change to the content shows.
     */
    public function test_finalise_and_verify(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$sampleid, , , $ben, $itemids] = $this->setup_sample();
        $id = validation::create('T1 validation', $sampleid);
        validation::add_validator($id, (object) ['userid' => 0, 'name' => 'Iris Independent', 'independent' => 1,
            'declared' => 1]);
        validation::set_judgement($id, $itemids[0], 'agree', '');
        validation::set_judgement($id, $itemids[1], 'disagree', 'PC 1.2 not evidenced in the case study.');
        $findingid = validation::add_finding($id, (object) ['type' => 'improvement', 'finding' => 'PC 1.2 benchmarks thin',
            'action' => 'Add a benchmark answer', 'ownerid' => $ben->id, 'duedate' => time() + WEEKSECS]);
        validation::set_summary($id, 'Two judgements reviewed.');

        $this->assertSame([], validation::finalise($id));
        $validation = validation::get($id);
        $this->assertTrue(validation::is_final($validation));
        $this->assertSame(64, strlen($validation->contenthash));
        $this->assertTrue(validation::verify($validation));

        // Locked.
        try {
            validation::set_judgement($id, $itemids[0], 'disagree', 'Changed my mind');
            $this->fail('A finalised validation should not change');
        } catch (\moodle_exception $e) {
            $this->assertSame('validationlocked', $e->errorcode);
        }

        // Closing the action is still allowed, and doesn't change the fingerprint.
        validation::close_action($findingid, 'Benchmark added to v1.1');
        $this->assertSame('closed', $DB->get_field(validation::FINDINGS, 'status', ['id' => $findingid]));
        $this->assertTrue(validation::verify(validation::get($id)));

        // The report: everything in the record, with the fingerprint; learners' names hidden when asked.
        $item = $DB->get_record(sampling::ITEMS, ['id' => $itemids[0]]);
        $learnername = fullname(\core_user::get_user($item->userid));
        $report = new validation_report(validation::get($id));
        $html = $report->build_html();
        foreach (
            ['Iris Independent', 'PC 1.2 not evidenced in the case study.', 'Add a benchmark answer',
                'Benchmark added to v1.1', 'Two judgements reviewed.', validation::get($id)->contenthash, $learnername] as $text
        ) {
            $this->assertStringContainsString(s($text), $html);
        }
        $this->assertStringNotContainsString(get_string('vreportdraft', 'report_evidencereporter'), $html);
        $this->assertStringStartsWith('%PDF', $report->build_pdf());
        $redacted = (new validation_report(validation::get($id), true))->build_html();
        $this->assertStringNotContainsString(s($learnername), $redacted);
        $this->assertStringContainsString(get_string('vreportlearner', 'report_evidencereporter', 1), $redacted);

        // A change made behind its back shows.
        $DB->set_field(validation::JUDGEMENTS, 'judgement', 'agree', ['validationid' => $id, 'sitemid' => $itemids[1]]);
        $this->assertFalse(validation::verify(validation::get($id)));
    }

    /**
     * A draft can be deleted with everything on it; a finalised one can't.
     */
    public function test_delete(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$sampleid, , , , $itemids] = $this->setup_sample();
        $id = validation::create('Draft', $sampleid);
        validation::add_validator($id, (object) ['userid' => 0, 'name' => 'Iris', 'declared' => 1]);
        validation::set_judgement($id, $itemids[0], 'agree', '');
        validation::delete($id);
        $this->assertFalse($DB->record_exists(validation::TABLE, ['id' => $id]));
        $this->assertFalse($DB->record_exists(validation::VALIDATORS, ['validationid' => $id]));
        $this->assertFalse($DB->record_exists(validation::JUDGEMENTS, ['validationid' => $id]));
        $this->assertTrue($DB->record_exists(sampling::TABLE, ['id' => $sampleid]));
    }
}
