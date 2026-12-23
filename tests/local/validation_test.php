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
        validation::add_validator($id, (object) ['userid' => $asha->id]);
        $warnings = validation::independence_warnings($validation);
        $this->assertStringContainsString('Asha Assessor assessed 2', implode(' ', $warnings));
        // Australian VET: the stronger flag takes the place of the general warning.
        $this->assertTrue(validation::not_independent($validation));
        $this->assertNotContains(get_string('validationwarnnoindependent', 'report_evidencereporter'), $warnings);
        $flag = s(get_string('validationnotindependent', 'report_evidencereporter'));
        $this->assertStringContainsString($flag, (new validation_report($validation))->build_html());
        $hidden = (new validation_report($validation, false, false))->build_html();
        $this->assertStringNotContainsString($flag, $hidden);
        $this->assertStringNotContainsString('Asha Assessor assessed 2', $hidden);
        // Other sectors: no flag, just the warning.
        foreach ([terms::UK_APPRENTICESHIP, terms::ZA_OCCUPATIONAL, terms::HIGHER_ED, terms::GENERIC] as $profile) {
            set_config('profile', $profile, 'report_evidencereporter');
            $this->assertFalse(validation::not_independent($validation), $profile);
            $this->assertContains(terms::str('validationwarnnoindependent'), validation::independence_warnings($validation));
        }
        set_config('profile', terms::AU_VET, 'report_evidencereporter');

        // An external, independent validator: Asha's involvement is still noted, but someone wasn't involved.
        validation::add_validator($id, (object) ['userid' => 0, 'name' => 'Iris Independent', 'organisation' => 'Peer RTO',
            'credentials' => 'TAE40122', 'independent' => 1, 'declared' => 0]);
        $warnings = validation::independence_warnings($validation);
        $this->assertNotContains(get_string('validationwarnnoindependent', 'report_evidencereporter'), $warnings);
        $this->assertFalse(validation::not_independent($validation));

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
     * Being able to edit a course isn't enough for the flag; declaring a part in the training is. It doesn't stop the
     * validation being finalised, and stays afterwards.
     */
    public function test_not_independent(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$sampleid, $course, , , $itemids] = $this->setup_sample();
        $colin = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher', ['firstname' => 'Colin',
            'lastname' => 'Builder']);
        $id = validation::create('T1 validation', $sampleid);
        $validatorid = validation::add_validator($id, (object) ['userid' => $colin->id]);
        $validation = validation::get($id);
        $this->assertFalse(validation::not_independent($validation));
        $this->assertContains(
            get_string('validationwarnnoindependent', 'report_evidencereporter'),
            validation::independence_warnings($validation)
        );
        foreach ($itemids as $itemid) {
            validation::set_judgement($id, $itemid, 'agree', '');
        }
        $this->setUser($colin);
        validation::declare_independence($validatorid, (object) ['designed' => 1]);
        validation::confirm($validatorid);
        $this->setAdminUser();
        $this->assertTrue(validation::not_independent($validation));
        $this->assertSame([], validation::finalise($id));
        $this->assertTrue(validation::not_independent(validation::get($id)));
        $this->assertTrue(validation::verify(validation::get($id)));
    }

    /**
     * The panel beside the Add validator box: currency up to date, lapsed or missing, credentials, and sampled judgements
     * they made.
     */
    public function test_validator_info(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$sampleid, , $asha] = $this->setup_sample();
        $validation = validation::get(validation::create('T1 validation', $sampleid));
        $info = fn() => \report_evidencereporter\output\validator_info::html($validation, $asha);
        $this->assertStringContainsString('Currency isn&#039;t set up', $info());

        $gen = $this->getDataGenerator();
        $gen->create_custom_profile_field(['shortname' => 'cred_tae', 'name' => 'TAE credential', 'datatype' => 'text',
            'visible' => 2]);
        $due = $gen->create_custom_profile_field(['shortname' => 'cred_due', 'name' => 'Currency due',
            'datatype' => 'datetime', 'visible' => 2]);
        set_config('credentialfields', 'cred_tae', 'report_evidencereporter');
        set_config('credentialduefield', 'cred_due', 'report_evidencereporter');
        credentials::reset_cache();
        $this->assertStringContainsString('No currency date recorded', $info());
        foreach ([['+1 year', 'Currency up to date'], ['-1 week', 'Currency lapsed']] as [$when, $expected]) {
            $DB->delete_records('user_info_data', ['userid' => $asha->id, 'fieldid' => $due->id]);
            $DB->insert_record('user_info_data', (object) ['userid' => $asha->id, 'fieldid' => $due->id,
                'data' => strtotime($when)]);
            credentials::reset_cache();
            $this->assertStringContainsString($expected, $info());
        }
        profile_save_custom_fields($asha->id, ['cred_tae' => 'TAE40122']);
        credentials::reset_cache();
        $this->assertStringContainsString('TAE40122', $info());
        $this->assertStringContainsString('Asha Assessor assessed 2', $info());
        credentials::reset_cache();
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

        foreach (validation::get_validators($id) as $validator) {
            validation::confirm((int) $validator->id, 'Signed validation report received');
        }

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

    /**
     * A validator confirms the record themselves, with the date and time; a change to the record means confirming
     * again, but another validator's declaration or confirmation doesn't; finalising waits for every confirmation.
     */
    public function test_validator_confirms(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$sampleid, , , , $itemids] = $this->setup_sample();
        $vera = $this->getDataGenerator()->create_user(['firstname' => 'Vera', 'lastname' => 'Validator']);
        $id = validation::create('T1 validation', $sampleid);
        $sink = $this->redirectMessages();
        $veraid = validation::add_validator($id, (object) ['userid' => $vera->id]);
        $messages = $sink->get_messages();
        $sink->close();
        $this->assertCount(1, $messages);
        $this->assertSame('validationconfirm', $messages[0]->eventtype);
        $this->assertSame("You've been asked to validate: T1 validation", $messages[0]->subject);
        $this->assertEquals($vera->id, $messages[0]->useridto);
        validation::set_judgement($id, $itemids[0], 'agree', '');
        validation::set_judgement($id, $itemids[1], 'agree', '');

        $this->assertContains(
            get_string('validationmissingconfirmation', 'report_evidencereporter', 'Vera Validator'),
            validation::missing(validation::get($id))
        );
        $this->assertCount(1, validation::for_validator((int) $vera->id));

        // Vera declares her independence, then confirms: her name, the date and time.
        $this->setUser($vera);
        validation::declare_independence($veraid, (object) []);
        validation::confirm($veraid);
        $record = $DB->get_record(validation::VALIDATORS, ['id' => $veraid]);
        $this->assertEquals(1, $record->confirmed);
        $this->assertEquals($vera->id, $record->confirmedby);
        $this->assertGreaterThan(0, (int) $record->timeconfirmed);
        $this->assertSame(validation::CONFIRM_DONE, validation::confirmation_state($record));
        $this->assertStringStartsWith('Confirmed ', validation::confirmation_text(
            $record,
            validation::reviewed_hash(validation::get($id))
        ));
        $this->setAdminUser();
        $this->assertSame([], validation::missing(validation::get($id)));

        // Another validator joining and declaring doesn't undo Vera's confirmation.
        $irisid = validation::add_validator($id, (object) ['userid' => 0, 'name' => 'Iris Independent', 'independent' => 1,
            'declared' => 1]);
        $this->assertSame(
            validation::CONFIRM_DONE,
            validation::confirmation_state($DB->get_record(validation::VALIDATORS, ['id' => $veraid]))
        );
        $this->assertSame(
            [get_string('validationmissingconfirmation', 'report_evidencereporter', 'Iris Independent')],
            validation::missing(validation::get($id))
        );

        // A change to the record: Vera needs to confirm again, and finalising waits.
        validation::set_summary($id, 'Both judgements agreed.');
        $record = $DB->get_record(validation::VALIDATORS, ['id' => $veraid]);
        $this->assertSame(validation::CONFIRM_STALE, validation::confirmation_state($record));
        validation::confirm($irisid, 'Signed validation report received by email');
        $this->assertSame(
            [get_string('validationstaleconfirmation', 'report_evidencereporter', 'Vera Validator')],
            validation::finalise($id)
        );
        $this->setUser($vera);
        validation::confirm($veraid);
        $this->setAdminUser();
        $this->assertSame([], validation::finalise($id));

        // The confirmations are part of the fingerprinted record.
        $validation = validation::get($id);
        $this->assertTrue(validation::verify($validation));
        $DB->set_field(validation::VALIDATORS, 'confirmnote', 'Changed later', ['id' => $irisid]);
        $this->assertFalse(validation::verify($validation));
    }

    /**
     * A validator with an account makes their own independence declaration: whoever adds them can't tick it for them, and
     * nobody else can make it. It comes before confirming, can be changed while a draft, and locks when finalised.
     */
    public function test_validator_declares(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$sampleid, , , , $itemids] = $this->setup_sample();
        $vera = $this->getDataGenerator()->create_user(['firstname' => 'Vera', 'lastname' => 'Validator']);
        $id = validation::create('T1 validation', $sampleid);
        foreach ($itemids as $itemid) {
            if (in_array($itemid, array_column(validation::get_items(validation::get($id)), 'id'))) {
                validation::set_judgement($id, (int) $itemid, 'agree', '');
            }
        }

        // The tick is ignored for someone on this site; the involvement entered is kept as a starting point.
        $veraid = validation::add_validator($id, (object) ['userid' => $vera->id, 'designed' => 1, 'declared' => 1]);
        $record = $DB->get_record(validation::VALIDATORS, ['id' => $veraid]);
        $this->assertEquals(0, $record->declared);
        $this->assertEquals(0, $record->timedeclared);
        $this->assertEquals(1, $record->designed);
        $undeclared = get_string('validationmissingdeclaration', 'report_evidencereporter', 'Vera Validator');
        $this->assertContains($undeclared, validation::missing(validation::get($id)));

        // Nobody else can make it, not even whoever records validations.
        try {
            validation::declare_independence($veraid, (object) []);
            $this->fail('Only Vera can declare');
        } catch (\moodle_exception $e) {
            $this->assertSame('validatordeclareself', $e->errorcode);
        }

        // A confirmation recorded for her doesn't make it ready to finalise.
        $sink = $this->redirectMessages();
        validation::confirm($veraid, 'Told me by phone');
        $this->assertSame([$undeclared], validation::finalise($id));

        // Vera declares before she confirms.
        $this->setUser($vera);
        try {
            validation::confirm($veraid);
            $this->fail('Declare first');
        } catch (\moodle_exception $e) {
            $this->assertSame('validatordeclarefirst', $e->errorcode);
        }
        $this->assertCount(0, $sink->get_messages());
        validation::declare_independence($veraid, (object) ['delivered' => 1]);
        $record = $DB->get_record(validation::VALIDATORS, ['id' => $veraid]);
        $this->assertEquals([0, 1, 0, 1], [$record->designed, $record->delivered, $record->independent, $record->declared]);
        $this->assertGreaterThan(0, (int) $record->timedeclared);
        $this->assertContains(
            get_string('validationwarndeclared', 'report_evidencereporter', 'Vera Validator'),
            validation::independence_warnings(validation::get($id))
        );
        // Everyone has now declared and confirmed, so the recorder is told.
        $this->assertCount(1, $sink->get_messages());
        $sink->close();

        // Changing the declaration doesn't undo a confirmation.
        validation::confirm($veraid);
        validation::declare_independence($veraid, (object) []);
        $record = $DB->get_record(validation::VALIDATORS, ['id' => $veraid]);
        $this->assertEquals(0, $record->delivered);
        $this->assertSame(validation::CONFIRM_DONE, validation::confirmation_state($record));

        // Locked once finalised.
        $this->setAdminUser();
        $this->assertSame([], validation::finalise($id));
        $this->setUser($vera);
        $this->expectException(\moodle_exception::class);
        validation::declare_independence($veraid, (object) []);
    }

    /**
     * Recording a confirmation for a validator needs a note saying how, and the right to record validations.
     */
    public function test_confirm_for_someone(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$sampleid, , $asha, , $itemids] = $this->setup_sample();
        $id = validation::create('T1 validation', $sampleid);
        $irisid = validation::add_validator($id, (object) ['userid' => 0, 'name' => 'Iris Independent', 'declared' => 1]);
        foreach ($itemids as $itemid) {
            validation::set_judgement($id, $itemid, 'agree', '');
        }

        try {
            validation::confirm($irisid, '  ');
            $this->fail('A note is needed');
        } catch (\moodle_exception $e) {
            $this->assertSame('validatorconfirmnoteneeded', $e->errorcode);
        }
        $this->setUser($asha);
        try {
            validation::confirm($irisid, 'Signed report received');
            $this->fail('Asha cannot record validations');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->setAdminUser();
        validation::confirm($irisid, 'Signed report received');
        $record = $DB->get_record(validation::VALIDATORS, ['id' => $irisid]);
        $text = validation::confirmation_text($record, validation::reviewed_hash(validation::get($id)));
        $this->assertStringContainsString('Recorded by Admin User', $text);
        $this->assertStringContainsString('Signed report received', $text);
    }

    /**
     * A validator with an account judges the sample themselves: asked when added, can't confirm until every judgement has
     * an answer, and the others are asked to confirm once it has. Saving skips what they didn't change.
     */
    public function test_validator_judges(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$sampleid, , , , $itemids] = $this->setup_sample();
        $gen = $this->getDataGenerator();
        $vera = $gen->create_user(['firstname' => 'Vera', 'lastname' => 'Validator']);
        $omar = $gen->create_user(['firstname' => 'Omar', 'lastname' => 'Validator']);
        $id = validation::create('T1 validation', $sampleid);
        $sink = $this->redirectMessages();
        $subjects = function () use ($sink): array {
            $lines = array_map(
                fn($m) => fullname(\core_user::get_user($m->useridto)) . ': ' . $m->subject,
                $sink->get_messages()
            );
            $sink->clear();
            sort($lines);
            return $lines;
        };
        $veraid = validation::add_validator($id, (object) ['userid' => $vera->id]);
        validation::add_validator($id, (object) ['userid' => $omar->id]);
        $this->assertSame([
            "Omar Validator: You've been asked to validate: T1 validation",
            "Vera Validator: You've been asked to validate: T1 validation",
        ], $subjects());
        $this->assertTrue(validation::can_answer(validation::get($id), (int) $vera->id));
        $this->assertFalse(validation::can_answer(validation::get($id), (int) $gen->create_user()->id));

        // Nothing to confirm yet.
        $this->setUser($vera);
        validation::declare_independence($veraid, (object) []);
        try {
            validation::confirm($veraid);
            $this->fail('Nothing is judged yet');
        } catch (\moodle_exception $e) {
            $this->assertSame('validatorconfirmunanswered', $e->errorcode);
        }
        $this->assertSame([], $subjects());

        // Vera judges the first; Omar, whose page was opened before that, judges the second. Vera's stays.
        $this->judge($id, [$itemids[0] => ['agree', '']]);
        $this->assertSame([], $subjects());
        $this->setUser($omar);
        $this->judge($id, [$itemids[1] => ['disagree', 'Not enough evidence.']], [$itemids[0]]);
        $judgements = validation::get_judgements($id);
        $this->assertSame('agree', $judgements[$itemids[0]]->judgement);
        $this->assertEquals($vera->id, $judgements[$itemids[0]]->userid);
        $this->assertEquals($omar->id, $judgements[$itemids[1]]->userid);
        $this->assertStringContainsString('Entered by Vera Validator', validation::item_labels(
            validation::get($id)
        )[$itemids[0]]['details']);

        // Everything is judged: Vera is asked to confirm, once. Omar saved the last one, so he isn't emailed.
        $this->assertSame(['Vera Validator: Please confirm the validation "T1 validation"'], $subjects());
        $this->assertSame(0, notifications::ready_to_confirm($id));
        $this->setUser($vera);
        validation::confirm($veraid);
        $this->assertSame(
            validation::CONFIRM_DONE,
            validation::confirmation_state(validation::get_validators($id)[0])
        );

        // Someone added now has only the record to confirm.
        $this->setAdminUser();
        $subjects();
        validation::add_validator($id, (object) ['userid' => $gen->create_user(['firstname' => 'Lee', 'lastname' => 'Late'])->id]);
        $this->assertSame(['Lee Late: Please confirm the validation "T1 validation"'], $subjects());

        // Locked once finalised.
        global $DB;
        $DB->set_field(validation::TABLE, 'status', validation::FINAL, ['id' => $id]);
        $this->assertFalse(validation::can_answer(validation::get($id), (int) $vera->id));
    }

    /**
     * Save the judgements form as the current user.
     *
     * @param int $id Validation
     * @param array $changes Sample item ID => [judgement, notes]
     * @param int[] $stale Items this person saw before anyone had judged them, and left alone
     */
    private function judge(int $id, array $changes, array $stale = []): void {
        $judgements = validation::get_judgements($id);
        $data = ['judgement' => [], 'notes' => [], 'seen' => []];
        $seen = fn(string $judgement, string $notes) => sha1($judgement . '|' . $notes);
        $labels = validation::item_labels(validation::get($id));
        foreach (array_keys($labels) as $itemid) {
            $j = in_array($itemid, $stale, true) ? null : ($judgements[$itemid] ?? null);
            [$was, $wasnotes] = [$j ? $j->judgement : '', $j ? $j->notes : ''];
            $data['seen'][$itemid] = $seen($was, $wasnotes);
            [$data['judgement'][$itemid], $data['notes'][$itemid]] = $changes[$itemid] ?? [$was, $wasnotes];
        }
        $form = new \report_evidencereporter\form\validation_judgements_form(null, ['items' => $labels,
            'judgements' => $judgements, 'nosummary' => true]);
        $form->save($id, (object) $data);
        notifications::ready_to_confirm($id);
    }
}
