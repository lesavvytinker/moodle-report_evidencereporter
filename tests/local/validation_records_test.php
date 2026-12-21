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

#[\PHPUnit\Framework\Attributes\CoversClass(validation_records::class)]
/**
 * Tests for the validation records in sample downloads.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\validation_records
 */
final class validation_records_test extends \advanced_testcase {
    /**
     * A sample of the unit in the course.
     *
     * @param string $name
     * @param int $unitid
     * @param int $courseid
     * @return int Sample ID
     */
    private function sample(string $name, int $unitid, int $courseid): int {
        global $DB;
        $now = time();
        $sampleid = $DB->insert_record(sampling::TABLE, (object) ['name' => $name, 'filters' => '{}', 'seed' => 1,
            'population' => 1, 'populationhash' => sha1($name), 'createdby' => 2, 'timecreated' => $now,
            'timemodified' => $now]);
        $learner = $this->getDataGenerator()->create_user();
        $DB->insert_record(sampling::ITEMS, (object) ['sampleid' => $sampleid, 'userid' => $learner->id,
            'competencyid' => $unitid, 'courseid' => $courseid, 'assessorid' => 2, 'result' => 'Competent',
            'proficiency' => 1, 'mark' => null, 'judged' => $now, 'groupkey' => '', 'reason' => 'drawn', 'replacesid' => 0,
            'removed' => 0, 'removedreason' => null, 'removedby' => 0, 'timeremoved' => 0, 'timecreated' => $now]);
        return (int) $sampleid;
    }

    /**
     * Mark a validation finalised at a time, with its fingerprint.
     *
     * @param int $id
     * @param int $time
     */
    private function finalise(int $id, int $time): void {
        global $DB;
        $DB->update_record(validation::TABLE, (object) ['id' => $id, 'status' => validation::FINAL, 'finalisedby' => 2,
            'timefinalised' => $time]);
        $DB->set_field(validation::TABLE, 'contenthash', validation::fingerprint(validation::get($id)), ['id' => $id]);
    }

    /**
     * This sample's validations, the latest finalised validation of the unit from another sample, and the tool's
     * pre-use review; files with a list.
     */
    public function test_for_sample(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'core_competency');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $fw = $cgen->create_framework();
        $unit = $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => 'CHCCCS007',
            'shortname' => 'Unit']);
        $unitid = (int) $unit->get('id');
        $course = $gen->create_course();
        $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Case study']);
        $cgen->create_course_module_competency(['cmid' => $assign->cmid, 'competencyid' => $unitid]);

        $sampleid = $this->sample('T2 sample', $unitid, (int) $course->id);
        $own = validation::create('T2 validation', $sampleid);
        $older = validation::create('2025 validation', $this->sample('2025 sample', $unitid, (int) $course->id));
        $this->finalise($older, time() - 2 * YEARSECS);
        $newer = validation::create('2026 validation', $this->sample('2026 sample', $unitid, (int) $course->id));
        $this->finalise($newer, time() - YEARSECS);
        $draft = validation::create('Draft elsewhere', $this->sample('Other draft', $unitid, (int) $course->id));
        $review = validation::create_preuse('Case study review', (int) $assign->cmid);
        // Supporting documents on the review and on this sample's own validation.
        foreach ([$review => 'Vera sheet.csv', $own => 'Marked sample.pdf'] as $vid => $name) {
            $draft = file_get_unused_draft_itemid();
            get_file_storage()->create_file_from_string(['contextid' => \context_user::instance(get_admin()->id)->id,
                'component' => 'user', 'filearea' => 'draft', 'itemid' => $draft, 'filepath' => '/',
                'filename' => $name], 'Content of ' . $name);
            validation_documents::save_draft($vid, $draft);
        }
        $this->finalise($review, time() - DAYSECS);

        $records = validation_records::for_sample($sampleid);
        $kinds = [];
        foreach ($records as $record) {
            $kinds[(int) $record->validation->id] = $record->kind;
        }
        $this->assertSame([
            $own => validation_records::KIND_SAMPLE,
            $newer => validation_records::KIND_OTHER,
            $review => validation_records::KIND_PREUSE,
        ], $kinds, 'Not the older or draft validations from other samples');
        $this->assertArrayNotHasKey($older, $kinds);
        $this->assertArrayNotHasKey($draft, $kinds);

        $files = validation_records::files($sampleid, true);
        $folder = get_string('vrecords', 'report_evidencereporter') . '/';
        // Three reports, the list and the review's document; this sample's own document is left out when names are hidden.
        $this->assertCount(5, $files);
        $docs = array_values(array_filter(array_keys($files), fn($p) => str_ends_with($p, '.csv') && str_contains($p, ' - ')));
        $this->assertCount(1, $docs);
        $this->assertStringEndsWith('/Vera sheet.csv', $docs[0]);
        $this->assertCount(6, validation_records::files($sampleid, false));
        $csv = $files[$folder . get_string('vrecords', 'report_evidencereporter') . '.csv'][0];
        $this->assertStringContainsString('2026 validation', $csv);
        $this->assertStringContainsString('CHCCCS007', $csv);
        $this->assertStringContainsString(get_string('vrecordskind_preuse', 'report_evidencereporter'), $csv);
        $this->assertStringContainsString('"' . get_string('yes') . '"', $csv, 'Fingerprints match');
        foreach ($files as $path => [$content]) {
            if (str_ends_with($path, '.pdf')) {
                $this->assertStringStartsWith('%PDF', $content);
            }
        }
    }

    /**
     * A sample of a unit nobody has validated has no records, and no folder.
     */
    public function test_none(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $sampleid = $this->sample('Lonely', 999999, (int) $course->id);
        $this->assertSame([], validation_records::for_sample($sampleid));
        $this->assertSame([], validation_records::files($sampleid, false));
    }
}
