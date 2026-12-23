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

use stdClass;

/**
 * Tests for the review sheet, importing it into a pre-use review, supporting documents, and validators answering on
 * Moodle.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\review_sheet
 * @covers     \report_evidencereporter\local\review_import
 * @covers     \report_evidencereporter\local\review_workbook
 * @covers     \report_evidencereporter\local\validation_documents
 * @covers     \report_evidencereporter\local\validation
 */
final class review_sheet_test extends \advanced_testcase {
    /**
     * A course with one assignment linked to a criterion, with tool details at version 1.0, and a draft pre-use review
     * of it with Vera as validator.
     *
     * @return stdClass
     */
    private function setup_review(): stdClass {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'core_competency');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $d = new stdClass();
        $d->course = $gen->create_course(['shortname' => 'CHCCCS007 T1 2027']);
        $fw = $cgen->create_framework(['shortname' => 'U', 'idnumber' => 'U-FW']);
        $unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'CHCCCS007',
            'shortname' => 'Develop and implement service programs']);
        $pc = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => '1.1',
            'shortname' => 'Criterion 1', 'parentid' => $unit->get('id')]);
        $cgen->create_course_competency(['courseid' => $d->course->id, 'competencyid' => $pc->get('id')]);
        $d->task = $gen->create_module('assign', ['course' => $d->course->id, 'name' => 'Assessment 1', 'grade' => 100]);
        $cgen->create_course_module_competency(['cmid' => $d->task->cmid, 'competencyid' => $pc->get('id')]);
        tool_details::save((int) $d->task->cmid, (object) ['toolversion' => '1.0',
            'conditions' => "Simulated workplace.\nTwo hours.", 'instructions' => 'Mark against the criteria.']);
        $d->cm = get_fast_modinfo($d->course)->get_cm($d->task->cmid);
        $d->vera = $gen->create_user(['firstname' => 'Vera', 'lastname' => 'Validator']);
        $d->id = validation::create_preuse('Pre-use review: Assessment 1', (int) $d->task->cmid);
        validation::add_validator($d->id, (object) ['userid' => $d->vera->id]);
        return $d;
    }

    /**
     * The sheet with answers filled in.
     *
     * @param stdClass $d
     * @param array $answers check ID => [answer, notes, finding, action]
     * @param callable|null $change Changes each row (by reference) before it's written
     * @return string CSV
     */
    private function filled(stdClass $d, array $answers, ?callable $change = null): string {
        $lines = findings_import::read_csv(review_sheet::csv($d->cm));
        $col = array_flip(array_keys(review_sheet::COLUMNS));
        $other = 0;
        foreach ($lines as $i => &$line) {
            if (!$i) {
                continue;
            }
            $key = $line[$col['checkid']];
            if ($key === review_sheet::FINDING_ROW) {
                $key = 'finding' . (++$other);
            }
            if (isset($answers[$key])) {
                [$line[$col['answer']], $line[$col['notes']], $line[$col['finding']], $line[$col['action']]] = $answers[$key];
            }
            if ($change) {
                $change($line, $col);
            }
        }
        unset($line);
        $handle = fopen('php://temp', 'r+');
        foreach ($lines as $line) {
            fputcsv($handle, $line, ',', '"', '');
        }
        rewind($handle);
        return stream_get_contents($handle);
    }

    /**
     * The sheet has a row per check with the question and the tool's facts, then rows for other findings.
     */
    public function test_sheet(): void {
        $d = $this->setup_review();
        $csv = review_sheet::csv($d->cm);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = findings_import::read_csv($csv);
        $this->assertSame(array_values(review_sheet::headings()), $lines[0]);
        $this->assertCount(1 + count(tool_review::CHECKS) + review_sheet::FINDING_ROWS, $lines);
        $col = array_flip(array_keys(review_sheet::COLUMNS));
        $this->assertSame('validity', $lines[1][$col['checkid']]);
        $this->assertStringContainsString('1.1 Criterion 1', $lines[1][$col['facts']]);
        $conditions = $lines[1 + array_search('conditions', array_keys(tool_review::CHECKS))];
        $this->assertStringContainsString("Simulated workplace.\nTwo hours.", $conditions[$col['facts']]);
        $this->assertSame((string) $d->task->cmid, end($lines)[$col['toolid']]);
        $this->assertSame('1.0', end($lines)[$col['toolversion']]);
        $this->assertSame(review_sheet::FINDING_ROW, end($lines)[$col['checkid']]);
        $this->assertStringContainsString('Assessment 1 1.0', review_sheet::filename($d->cm));
        $this->assertNotNull(review_sheet::links($d->cm)['guide']);
    }

    /**
     * Answers words: Yes, No, N/A and their variations; anything else is not an answer.
     */
    public function test_response(): void {
        $this->assertSame('yes', review_import::response(' Yes '));
        $this->assertSame('yes', review_import::response('y'));
        $this->assertSame('no', review_import::response('NO'));
        $this->assertSame('na', review_import::response('N/A'));
        $this->assertSame('na', review_import::response('Not applicable'));
        $this->assertSame('', review_import::response(''));
        $this->assertNull(review_import::response('maybe'));
    }

    /**
     * Preview then import: answers set, a bad answer and a No without notes flagged, findings become strengths or
     * improvements (with no owner yet), and the sheet is kept as a document. With a check unanswered, nobody can confirm.
     */
    public function test_import(): void {
        $d = $this->setup_review();
        validation::set_check($d->id, 'validity', 'yes', 'Looks right.');
        $this->setUser($d->vera);
        validation::declare_independence((int) validation::get_validators($d->id)[0]->id, (object) []);
        $this->setAdminUser();

        $answers = array_fill_keys(array_keys(tool_review::CHECKS), ['Yes', '', '', '']);
        $answers['validity'] = ['Yes', 'Looks right.', '', ''];
        $answers['sufficiency'] = ['No', '', 'One task only for 1.1.', 'Add a second observation.'];
        $answers['currency'] = ['Maybe', '', '', ''];
        $answers['finding1'] = ['', '', 'Clear instructions.', ''];
        $answers['finding2'] = ['', '', '', 'An action with no finding'];
        $csv = $this->filled($d, $answers);
        $validation = validation::get($d->id);
        $preview = review_import::preview($csv, $validation);
        $this->assertSame('', $preview->error);
        $this->assertSame('', $preview->warning);
        $bycheck = [];
        foreach ($preview->checks as $row) {
            $bycheck[$row->check] = $row;
        }
        $this->assertSame(findings_import::SAME, $bycheck['validity']->status);
        $this->assertSame(findings_import::NEW, $bycheck['sufficiency']->status);
        $this->assertNotSame('', $bycheck['sufficiency']->message);
        $this->assertSame(findings_import::ERROR, $bycheck['currency']->status);
        $this->assertSame(findings_import::NEW, $bycheck['fairness']->status);
        $this->assertCount(3, $preview->findings);
        [$improvement, $strength, $noaction] = $preview->findings;
        $this->assertSame('improvement', $improvement->type);
        $prefix = get_string('preusecheck_sufficiency', 'report_evidencereporter') . ': ';
        $this->assertStringStartsWith($prefix, $improvement->finding);
        $this->assertSame('strength', $strength->type);
        $this->assertSame(findings_import::ERROR, $noaction->status);
        // Six checks (all but validity, same, and currency, not an answer) and two findings.
        $this->assertSame(8, review_import::saving($preview));

        $draft = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string(['contextid' => \context_user::instance(get_admin()->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draft, 'filepath' => '/',
            'filename' => 'Vera review.csv'], $csv);
        findings_import::set_pending($d->id, $draft);
        $counts = review_import::import_pending($validation);
        $this->assertSame(6, $counts->checks);
        $this->assertSame(2, $counts->findings);
        $this->assertNull(findings_import::pending_file($d->id));
        $checks = validation::get_checks($d->id);
        $this->assertSame('no', $checks['sufficiency']->response);
        $this->assertArrayNotHasKey('currency', $checks);
        $findings = validation::get_findings($d->id);
        $this->assertCount(2, $findings);
        $docs = validation_documents::get($d->id);
        $this->assertCount(1, $docs);
        $this->assertStringEndsWith('Vera review.csv', $docs[0]->get_filename());

        $validation = validation::get($d->id);
        $validator = validation::get_validators($d->id)[0];
        $this->assertSame(validation::CONFIRM_NONE, validation::confirmation_state($validator));
        $missing = implode(' ', validation::missing($validation));
        $this->assertStringContainsString(get_string('validationmissingaction', 'report_evidencereporter'), $missing);
        $this->assertCount(2, validation::unanswered($validation));

        // Importing again changes nothing: answers and findings are already there.
        $preview = review_import::preview($csv, $validation);
        $this->assertSame(0, review_import::saving($preview));
    }

    /**
     * A sheet for another tool is refused; one for another version of this tool is a warning.
     */
    public function test_wrong_tool(): void {
        $d = $this->setup_review();
        $validation = validation::get($d->id);
        $csv = $this->filled($d, ['validity' => ['Yes', '', '', '']], function (&$line, $col) {
            $line[$col['toolid']] = '999999';
        });
        $preview = review_import::preview($csv, $validation);
        $this->assertSame(get_string('rimportwrongtool', 'report_evidencereporter'), $preview->error);

        $csv = $this->filled($d, ['validity' => ['Yes', '', '', '']], function (&$line, $col) {
            $line[$col['toolversion']] = '0.9';
        });
        $preview = review_import::preview($csv, $validation);
        $this->assertSame('', $preview->error);
        $this->assertStringContainsString('0.9', $preview->warning);

        $preview = review_import::preview("Something,Else\n1,2\n", $validation);
        $this->assertNotSame('', $preview->error);
    }

    /**
     * Supporting documents are part of the fingerprint: they lock at finalising, and a file changed afterwards shows.
     * Records finalised without documents keep their fingerprint.
     */
    public function test_documents_fingerprinted(): void {
        $d = $this->setup_review();
        $before = validation::fingerprint(validation::get($d->id));
        $draft = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string(['contextid' => \context_user::instance(get_admin()->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draft, 'filepath' => '/',
            'filename' => 'Vera email.pdf'], 'Signed off.');
        validation_documents::save_draft($d->id, $draft);
        $this->assertCount(1, validation_documents::get($d->id));
        $this->assertArrayHasKey('documents', validation::content(validation::get($d->id)));
        $this->assertNotSame($before, validation::fingerprint(validation::get($d->id)));
        $this->assertTrue(validation_documents::can_view($d->id, (int) $d->vera->id));
        $this->assertFalse(validation_documents::can_view($d->id, (int) $this->getDataGenerator()->create_user()->id));

        foreach (array_keys(tool_review::CHECKS) as $check) {
            validation::set_check($d->id, $check, 'yes', '');
        }
        $this->setUser($d->vera);
        validation::declare_independence((int) validation::get_validators($d->id)[0]->id, (object) []);
        validation::confirm((int) validation::get_validators($d->id)[0]->id);
        $this->setAdminUser();
        $this->assertSame([], validation::finalise($d->id));
        $this->assertTrue(validation::verify(validation::get($d->id)));

        // Locked.
        try {
            validation_documents::save_draft($d->id, file_get_unused_draft_itemid());
            $this->fail('Documents changed on a finalised record');
        } catch (\moodle_exception $e) {
            $this->assertSame('validationlocked', $e->errorcode);
        }
        // A file swapped behind Moodle's back shows.
        $doc = validation_documents::get($d->id)[0];
        $doc->replace_file_with(get_file_storage()->create_file_from_string(['contextid' => 1, 'component' => 'user',
            'filearea' => 'draft', 'itemid' => file_get_unused_draft_itemid(), 'filepath' => '/', 'filename' => 'x'], 'Edited.'));
        $this->assertFalse(validation::verify(validation::get($d->id)));
    }

    /**
     * A validator answers the checks and suggests findings on a draft review they're named on, with their name kept;
     * the compliance manager gives the suggested action an owner.
     */
    public function test_validator_answers(): void {
        $d = $this->setup_review();
        $other = $this->getDataGenerator()->create_user();
        $validation = validation::get($d->id);
        $this->assertTrue(validation::can_answer($validation, (int) $d->vera->id));
        $this->assertFalse(validation::can_answer($validation, (int) $other->id));

        $this->setUser($d->vera);
        validation::set_check($d->id, 'validity', 'no', 'Criterion 1.1 is not assessed.');
        $findingid = validation::add_finding($d->id, (object) ['type' => 'improvement',
            'finding' => 'Criterion 1.1 is not assessed.', 'action' => 'Add a question on 1.1.']);
        $this->assertSame((int) $d->vera->id, (int) validation::get_checks($d->id)['validity']->userid);
        $finding = validation::get_findings($d->id)[0];
        $this->assertSame((int) $d->vera->id, (int) $finding->createdby);
        $this->assertSame(0, (int) $finding->ownerid);

        validation::declare_independence((int) validation::get_validators($d->id)[0]->id, (object) []);
        foreach (array_keys(tool_review::CHECKS) as $check) {
            if ($check !== 'validity') {
                validation::set_check($d->id, $check, 'yes', '');
            }
        }
        validation::confirm((int) validation::get_validators($d->id)[0]->id);
        $this->setAdminUser();
        $colin = $this->getDataGenerator()->create_user(['firstname' => 'Colin', 'lastname' => 'Builder']);
        validation::update_finding($d->id, $findingid, (object) ['type' => 'improvement', 'finding' => $finding->finding,
            'action' => $finding->action, 'ownerid' => $colin->id, 'duedate' => time() + WEEKSECS]);
        $finding = validation::get_findings($d->id)[0];
        $this->assertSame((int) $colin->id, (int) $finding->ownerid);
        $this->assertSame((int) $d->vera->id, (int) $finding->createdby);
        // Giving the action an owner doesn't need Vera to confirm again; changing the finding does.
        $validator = validation::get_validators($d->id)[0];
        $this->assertSame(validation::CONFIRM_DONE, validation::confirmation_state($validator));
        validation::update_finding($d->id, $findingid, (object) ['type' => 'improvement', 'finding' => 'Changed.',
            'action' => $finding->action, 'ownerid' => $colin->id]);
        $this->assertSame(validation::CONFIRM_STALE, validation::confirmation_state($validator));
        validation::update_finding($d->id, $findingid, (object) ['type' => 'improvement', 'finding' => $finding->finding,
            'action' => $finding->action, 'ownerid' => $colin->id, 'duedate' => $finding->duedate]);

        // The report says who answered and who added the finding.
        $html = (new validation_report(validation::get($d->id)))->build_html();
        $this->assertStringContainsString('Answered by Vera Validator', $html);
        $this->assertStringContainsString('Added by Vera Validator', $html);

        // Not once it's a post-assessment validation or finalised.
        foreach (array_keys(tool_review::CHECKS) as $check) {
            validation::set_check($d->id, $check, 'yes', '');
        }
        $this->setUser($d->vera);
        validation::declare_independence((int) validation::get_validators($d->id)[0]->id, (object) []);
        validation::confirm((int) validation::get_validators($d->id)[0]->id);
        $this->setAdminUser();
        $this->assertSame([], validation::finalise($d->id));
        $this->assertFalse(validation::can_answer(validation::get($d->id), (int) $d->vera->id));
    }

    /**
     * The Excel workbook: built with the checks and tabs, filled in and signed by the external validator, read back,
     * imported, and their confirmation recorded from the sign-off.
     */
    public function test_workbook(): void {
        $d = $this->setup_review();
        validation::add_validator($d->id, (object) ['name' => 'Eve External', 'organisation' => 'Peer RTO',
            'declared' => 1]);
        $content = review_workbook::build($d->cm);
        $this->assertTrue(review_workbook::is_workbook($content));
        $this->assertStringEndsWith('.xlsx', review_workbook::filename($d->cm));

        // The validator fills it in.
        $path = make_request_directory() . '/filled.xlsx';
        file_put_contents($path, $content);
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $this->assertSame(['Instructions', 'Review', 'Sign-off'], $book->getSheetNames());
        $review = $book->getSheetByName('Review');
        $headings = $review->rangeToArray('A1:K1')[0];
        $col = fn(string $key) => chr(ord('A') + array_search(review_sheet::headings()[$key], $headings, true));
        $this->assertSame('validity', $review->getCell($col('checkid') . '2')->getValue());
        $this->assertFalse($review->getColumnDimension($col('checkid'))->getVisible());
        $this->assertTrue($review->getProtection()->getSheet());
        $rows = 1 + count(tool_review::CHECKS);
        for ($r = 2; $r <= $rows; $r++) {
            $review->setCellValue($col('answer') . $r, 'Yes');
        }
        $review->setCellValue($col('answer') . '3', 'No');
        $review->setCellValue($col('notes') . '3', "Only one task covers 1.1.\nAdd another.");
        $review->setCellValue($col('finding') . ($rows + 1), 'Clear marking guide.');
        $sign = $book->getSheetByName('Sign-off');
        foreach ($sign->toArray() as $i => $row) {
            $value = [get_string('rbooksign_name', 'report_evidencereporter') => 'Eve External',
                get_string('rbooksign_organisation', 'report_evidencereporter') => 'Peer RTO',
                get_string('rbooksign_date', 'report_evidencereporter') => '20/12/2026',
                get_string('rbooksign_confirm', 'report_evidencereporter') => 'Yes'][$row[0]] ?? null;
            if ($value !== null) {
                $sign->setCellValue('B' . ($i + 1), $value);
            }
        }
        \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, 'Xlsx')->save($path);
        $filled = file_get_contents($path);

        $read = review_workbook::read($filled);
        $this->assertSame('Eve External', $read->signoff['name']);
        $preview = review_import::preview($filled, validation::get($d->id));
        $this->assertSame('', $preview->error);
        $this->assertSame(count(tool_review::CHECKS) + 1, review_import::saving($preview));
        $this->assertSame('Eve External', $preview->signer->name);

        $draft = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string(['contextid' => \context_user::instance(get_admin()->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draft, 'filepath' => '/',
            'filename' => 'Eve review.xlsx'], $filled);
        findings_import::set_pending($d->id, $draft);
        $counts = review_import::import_pending(validation::get($d->id));
        $this->assertSame('Eve External', $counts->confirmed);
        $checks = validation::get_checks($d->id);
        $this->assertSame('no', $checks['sufficiency']->response);
        $this->assertSame("Only one task covers 1.1.\nAdd another.", $checks['sufficiency']->notes);
        $eve = array_values(array_filter(validation::get_validators($d->id), fn($v) => $v->name === 'Eve External'))[0];
        $this->assertSame(validation::CONFIRM_DONE, validation::confirmation_state($eve));
        $this->assertStringContainsString('20/12/2026', $eve->confirmnote);

        // Signed by someone not on the review: nothing recorded for them.
        $sign->setCellValue('B3', 'Someone Else');
        \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, 'Xlsx')->save($path);
        $preview = review_import::preview(file_get_contents($path), validation::get($d->id));
        $this->assertNull($preview->signer);
        $this->assertStringContainsString('Someone Else', $preview->signmessage);
    }
}
