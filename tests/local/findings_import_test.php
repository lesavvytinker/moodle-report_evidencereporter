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

/**
 * Tests for importing a validator's findings from the sample register.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\findings_import
 */
final class findings_import_test extends \advanced_testcase {
    /**
     * A validation of a sample of four judgements in one unit, the third swapped out.
     *
     * @return array [validation, itemids (all four, in order)]
     */
    private function setup_validation(): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['shortname' => 'CHCCCS007 T1 2027']);
        $framework = $gen->get_plugin_generator('core_competency')->create_framework();
        $unit = $gen->get_plugin_generator('core_competency')->create_competency([
            'competencyframeworkid' => $framework->get('id'), 'shortname' => 'Develop and implement service programs',
            'idnumber' => 'CHCCCS007']);
        $asha = $gen->create_user(['firstname' => 'Asha', 'lastname' => 'Assessor']);
        $now = time();
        $sampleid = $DB->insert_record(sampling::TABLE, (object) ['name' => 'T1 sample', 'filters' => '{}', 'seed' => 1234,
            'population' => 10, 'populationhash' => sha1('x'), 'createdby' => 2, 'timecreated' => $now,
            'timemodified' => $now]);
        $itemids = [];
        foreach ([0, 0, 1, 0] as $removed) {
            $learner = $gen->create_user();
            $itemids[] = (int) $DB->insert_record(sampling::ITEMS, (object) ['sampleid' => $sampleid,
                'userid' => $learner->id, 'competencyid' => $unit->get('id'), 'courseid' => $course->id,
                'assessorid' => $asha->id, 'result' => 'Competent', 'proficiency' => 1, 'mark' => null, 'judged' => $now,
                'groupkey' => '', 'reason' => 'drawn', 'replacesid' => 0, 'removed' => $removed,
                'removedreason' => $removed ? 'Withdrew' : null, 'removedby' => 0, 'timeremoved' => 0,
                'timecreated' => $now]);
        }
        $id = validation::create('T1 validation', $sampleid);
        return [validation::get($id), $itemids];
    }

    /**
     * The sample's own register with the validator's columns filled in.
     *
     * @param \stdClass $validation
     * @param array $answers number => [confirmed, findings]
     * @param string $separator
     * @return string CSV
     */
    private function filled_register(\stdClass $validation, array $answers, string $separator = ','): string {
        $lines = findings_import::read_csv(sampling::register_csv((int) $validation->sampleid));
        foreach ($lines as $i => &$line) {
            if ($i && isset($answers[(int) $line[0]])) {
                [$confirmed, $findings] = $answers[(int) $line[0]];
                $line[count($line) - 1] = $confirmed;
                $line[count($line) - 2] = $findings;
            }
        }
        unset($line);
        return implode("\r\n", array_map(fn($line) => implode($separator, array_map(
            fn($v) => '"' . str_replace('"', '""', (string) $v) . '"',
            $line
        )), $lines)) . "\r\n";
    }

    /**
     * Y, Y with a finding and N with a reason import; N without a reason, a swapped-out row and a blank row don't.
     */
    public function test_preview_and_apply(): void {
        [$validation, $itemids] = $this->setup_validation();
        $csv = $this->filled_register($validation, [
            1 => ['Y', ''],
            2 => ['y', 'Benchmark answers would help'],
            3 => ['Y', ''],
            4 => ['N', ''],
        ]);
        $preview = findings_import::preview($csv, $validation);
        $this->assertSame('', $preview->error);
        $status = array_column(array_map(fn($r) => (array) $r, $preview->rows), 'status', 'number');
        $this->assertSame(['1' => 'new', '2' => 'new', '3' => 'skip', '4' => 'error'], $status);
        $this->assertSame('agreenotes', $preview->rows[1]->judgement);
        $this->assertSame(get_string('importfindingsnoreason', 'report_evidencereporter'), $preview->rows[3]->message);

        $this->assertSame(2, findings_import::apply($validation, $preview));
        $judgements = validation::get_judgements((int) $validation->id);
        $this->assertSame('agree', $judgements[$itemids[0]]->judgement);
        $this->assertSame('Benchmark answers would help', $judgements[$itemids[1]]->notes);
        $this->assertArrayNotHasKey($itemids[2], $judgements);

        // The same file again: already recorded. A fixed row 4 and a changed row 1.
        $csv = $this->filled_register($validation, [
            1 => ['N', 'PC 1.2 not evidenced'],
            2 => ['Y', 'Benchmark answers would help'],
            4 => ['N', 'No third-party report'],
        ], ';');
        $preview = findings_import::preview("\xEF\xBB\xBF" . $csv, $validation);
        $status = array_column(array_map(fn($r) => (array) $r, $preview->rows), 'status', 'number');
        $this->assertSame(['1' => 'changed', '2' => 'same', '3' => 'skip', '4' => 'new'], $status);
        $this->assertSame(2, findings_import::apply($validation, $preview));
        $this->assertSame('disagree', validation::get_judgements((int) $validation->id)[$itemids[0]]->judgement);
    }

    /**
     * Nothing is guessed: unknown numbers, a different unit, repeated rows and unknown answers are reported; a file
     * that isn't a register says so.
     */
    public function test_problems(): void {
        [$validation] = $this->setup_validation();
        $csv = $this->filled_register($validation, [1 => ['maybe', ''], 2 => ['Y', '']]);
        $csv = str_replace('CHCCCS007 Develop and implement service programs', 'CHCCCS004 Assess co-existing needs', $csv);
        $csv .= '"9"' . str_repeat(',""', 16) . ',"Y"' . "\r\n";
        $csv .= '"2"' . str_repeat(',""', 16) . ',"Y"' . "\r\n";
        $rows = findings_import::preview($csv, $validation)->rows;
        $messages = array_column(array_map(fn($r) => (array) $r, $rows), 'message', 'number');
        $this->assertStringContainsString("doesn't match the sample", $rows[0]->message);
        $this->assertSame(get_string('importfindingsnorow', 'report_evidencereporter', '9'), $messages['9']);
        $this->assertSame(get_string('importfindingstwice', 'report_evidencereporter', '2'), end($rows)->message);

        $this->assertNotSame('', findings_import::preview("Name,Mark\nFinn,80\n", $validation)->error);
        $this->assertNotSame('', findings_import::preview('', $validation)->error);
    }

    /**
     * An upload waits to be imported; importing keeps the file with the validation and makes validators who confirmed
     * confirm again.
     */
    public function test_pending_and_import(): void {
        global $USER;
        [$validation, $itemids] = $this->setup_validation();
        $validatorid = validation::add_validator((int) $validation->id, (object) ['userid' => 0, 'name' => 'Iris',
            'declared' => 1]);
        foreach ($itemids as $itemid) {
            validation::set_judgement((int) $validation->id, (int) $itemid, 'agreenotes', 'By phone');
        }
        validation::confirm($validatorid, 'Signed report received');

        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string(['contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftitemid, 'filepath' => '/',
            'filename' => 'Sample register.csv'], $this->filled_register($validation, [1 => ['Y', ''], 2 => ['Y', '']]));
        $this->assertNotNull(findings_import::set_pending((int) $validation->id, $draftitemid));
        $this->assertSame('Sample register.csv', findings_import::pending_file((int) $validation->id)->get_filename());

        $this->assertSame(2, findings_import::import_pending($validation));
        $this->assertNull(findings_import::pending_file((int) $validation->id));
        $files = findings_import::imported_files((int) $validation->id);
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('Sample register.csv', $files[0]->get_filename());
        $this->assertSame(validation::CONFIRM_STALE, validation::confirmation_state(
            validation::get_validators((int) $validation->id)[0]
        ));

        validation::delete((int) $validation->id);
        $this->assertSame([], findings_import::imported_files((int) $validation->id));
    }
}
