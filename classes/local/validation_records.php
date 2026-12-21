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
 * The validation records that go with a validation sample's download: validations made from the sample, the latest
 * finalised validations of the sample's units from other samples, and the latest finalised pre-use review of each
 * assessment tool for those units. Each as its validation report (PDF), with a list.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_records {
    /** @var string This sample's own validations. */
    public const KIND_SAMPLE = 'sample';
    /** @var string Validations of the same units from other samples. */
    public const KIND_OTHER = 'other';
    /** @var string Pre-use reviews of the tools. */
    public const KIND_PREUSE = 'preuse';

    /**
     * The records for a sample.
     *
     * @param int $sampleid
     * @return stdClass[] validation, kind, covers (unit labels or the tool's name)
     */
    public static function for_sample(int $sampleid): array {
        global $DB;
        $items = sampling::get_items($sampleid, false);
        $unitids = [];
        $courseids = [];
        foreach ($items as $item) {
            $unitids[(int) $item->competencyid] = true;
            $courseids[(int) $item->courseid] = true;
        }
        $unitids = array_keys($unitids);
        $labels = [];
        foreach ($unitids as $unitid) {
            $unit = $DB->get_record('competency', ['id' => $unitid], 'id, shortname, idnumber');
            if ($unit) {
                $labels[$unitid] = scope::unit_label($unit);
            }
        }
        $records = [];

        // Validations made from this sample, finalised or not.
        $own = $DB->get_records(validation::TABLE, ['sampleid' => $sampleid, 'type' => validation::TYPE_POST], 'timecreated');
        foreach ($own as $v) {
            $records['v' . $v->id] = (object) ['validation' => $v, 'kind' => self::KIND_SAMPLE, 'covers' => $labels];
        }

        // The latest finalised validation of each unit from another sample.
        if ($unitids) {
            [$insql, $params] = $DB->get_in_or_equal($unitids, SQL_PARAMS_NAMED, 'vru');
            $sql = "SELECT DISTINCT v.id, si.competencyid, v.timefinalised
                      FROM {" . sampling::ITEMS . "} si
                      JOIN {" . validation::TABLE . "} v ON v.sampleid = si.sampleid
                     WHERE si.competencyid {$insql} AND si.removed = 0 AND v.type = :post AND v.status = :final
                           AND v.sampleid <> :sampleid";
            $latest = [];
            foreach (
                $DB->get_records_sql($sql, $params + ['post' => validation::TYPE_POST, 'final' => validation::FINAL,
                    'sampleid' => $sampleid]) as $r
            ) {
                $unitid = (int) $r->competencyid;
                if (!isset($latest[$unitid]) || (int) $r->timefinalised > $latest[$unitid]->timefinalised) {
                    $latest[$unitid] = $r;
                }
            }
            foreach ($latest as $unitid => $r) {
                $key = 'v' . $r->id;
                if (!isset($records[$key])) {
                    $records[$key] = (object) ['validation' => validation::get((int) $r->id), 'kind' => self::KIND_OTHER,
                        'covers' => []];
                }
                if ($records[$key]->kind === self::KIND_OTHER) {
                    $records[$key]->covers[$unitid] = $labels[$unitid] ?? '';
                }
            }
        }

        // The latest finalised pre-use review of each tool assessing the units.
        foreach (array_keys($courseids) as $courseid) {
            try {
                $assessments = marking::get_assessments($courseid, $unitids);
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($assessments as $cmid => $assessment) {
                $review = validation::latest_preuse((int) $cmid);
                if ($review && !isset($records['v' . $review->id])) {
                    $records['v' . $review->id] = (object) ['validation' => $review, 'kind' => self::KIND_PREUSE,
                        'covers' => [$assessment->cm->get_formatted_name()]];
                }
            }
        }
        return array_values($records);
    }

    /**
     * The files for a sample's download: each record's report and a list, in a "Validation records" folder.
     *
     * @param int $sampleid
     * @param bool $redactlearners Hide learner names in this sample's own validations (other samples' always are)
     * @return array path => [contents], for {@see \zip_packer::archive_to_pathname()}
     */
    public static function files(int $sampleid, bool $redactlearners): array {
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $folder = clean_filename($str('vrecords')) . '/';
        $files = [];
        $list = [[$str('vrecordsrecord'), $str('vrecordskind'), $str('vrecordscovers'), $str('validationstatus'),
            $str('validationfinalisedon'), $str('vrecordsfingerprint'), get_string('bulkfile', 'report_evidencereporter'),
            $str('vdocs')]];
        foreach (self::for_sample($sampleid) as $record) {
            $v = $record->validation;
            $final = validation::is_final($v);
            $report = new validation_report($v, $record->kind === self::KIND_SAMPLE ? $redactlearners : true);
            $filename = $report->get_filename();
            $n = 2;
            while (isset($files[$folder . $filename])) {
                $filename = preg_replace('/\.pdf$/', '', $report->get_filename()) . ' (' . $n++ . ').pdf';
            }
            try {
                $files[$folder . $filename] = [$report->build_pdf()];
            } catch (\Throwable $e) {
                debugging('Evidence Reporter: a validation report could not be built: ' . $e->getMessage(), DEBUG_DEVELOPER);
                $filename = '';
            }
            // Supporting documents, beside the report. They can't be redacted, so they're left out where learner names
            // are hidden: other samples' validations, and this sample's when the download hides names.
            $docs = 0;
            $withdocs = $record->kind === self::KIND_PREUSE || ($record->kind === self::KIND_SAMPLE && !$redactlearners);
            if ($filename !== '' && $withdocs) {
                $docfolder = $folder . validation_documents::folder_for($filename) . '/';
                foreach (validation_documents::get((int) $v->id) as $doc) {
                    $files[$docfolder . $doc->get_filename()] = [$doc->get_content()];
                    $docs++;
                }
            }
            $matches = $final ? validation::verify($v) : null;
            $list[] = [
                format_string($v->name),
                $str('vrecordskind_' . $record->kind),
                implode('; ', array_filter($record->covers)),
                $str($final ? 'validationstatus_final' : 'validationstatus_draft'),
                $final ? dates::datetime((int) $v->timefinalised) : '',
                $matches === null ? '' : get_string($matches ? 'yes' : 'no'),
                $filename,
                $docs ? validation_documents::folder_for($filename) . ' (' . $docs . ')' : '',
            ];
        }
        if (count($list) === 1) {
            return [];
        }
        $csv = '';
        foreach ($list as $line) {
            $csv .= implode(',', array_map(fn($v) => '"' . str_replace('"', '""', (string) $v) . '"', $line)) . "\r\n";
        }
        $files[$folder . clean_filename($str('vrecords')) . '.csv'] = [$csv];
        return $files;
    }
}
