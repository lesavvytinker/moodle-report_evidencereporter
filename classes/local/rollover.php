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

use cm_info;
use stdClass;

/**
 * Rollover: where restored activities came from (so pre-use reviews carry over), and a check that a course restored for
 * the next intake has everything the suite needs: tool details, pre-use reviews, competency links, checklist mappings and
 * the course's RA and LLN default, compared with the course it was copied from.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rollover {
    /** @var string Where restored activities came from. */
    public const TABLE = 'report_evidencereporter_orig';

    /** @var string Check passed. */
    public const OK = 'ok';
    /** @var string Worth a look. */
    public const WARN = 'warn';
    /** @var string Missing. */
    public const MISSING = 'missing';

    /**
     * Where an activity came from, if it was restored or duplicated.
     *
     * @param int $cmid
     * @return stdClass|null cmid, sourcecmid, origincmid
     */
    public static function origin(int $cmid): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['cmid' => $cmid]) ?: null;
    }

    /**
     * The course an activity was copied from, by name (or a note that it's gone).
     *
     * @param int $cmid
     * @return string
     */
    public static function source_name(int $cmid): string {
        global $DB;
        $origin = self::origin($cmid);
        if (!$origin) {
            return '';
        }
        $courseid = $DB->get_field('course_modules', 'course', ['id' => $origin->origincmid]);
        $shortname = $courseid ? $DB->get_field('course', 'shortname', ['id' => $courseid]) : false;
        return $shortname !== false ? format_string($shortname)
            : get_string('rolloversourcegone', 'report_evidencereporter');
    }

    /**
     * Forget where a deleted activity came from.
     *
     * @param int $cmid
     */
    public static function delete_for_activity(int $cmid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['cmid' => $cmid]);
    }

    /**
     * Activities that carry another's pre-use review and have none of their own.
     *
     * @return stdClass[] origin records
     */
    public static function carrying(): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT o.*
               FROM {" . self::TABLE . "} o
               JOIN {course_modules} cm ON cm.id = o.cmid AND cm.deletioninprogress = 0
              WHERE NOT EXISTS (SELECT 1 FROM {" . validation::TABLE . "} v
                                 WHERE v.cmid = o.cmid AND v.type = :pre AND v.status = :final)",
            ['pre' => validation::TYPE_PRE, 'final' => validation::FINAL]
        );
    }

    /**
     * The rollover check for a course: each assessment linked to a unit, and the course's RA and LLN default, against
     * the course(s) its activities were copied from.
     *
     * @param int $courseid
     * @return stdClass sources (courseid => shortname), default (status, text), rows (stdClass: cm, source, tool,
     *     review, links, checklist, status), counts (ok, warn, missing)
     */
    public static function check(int $courseid): stdClass {
        global $DB;
        $str = fn($k, $a = null) => terms::str($k, $a);
        $result = (object) ['sources' => [], 'rows' => [], 'counts' => [self::OK => 0, self::WARN => 0, self::MISSING => 0]];
        $units = marking::get_units($courseid);
        $sourcecourses = [];
        foreach (marking::get_assessments($courseid, array_keys($units)) as $cmid => $assessment) {
            $cm = $assessment->cm;
            $origin = self::origin((int) $cmid);
            $sourcecm = null;
            if ($origin) {
                $sourcecourse = $DB->get_field('course_modules', 'course', ['id' => $origin->sourcecmid]);
                if ($sourcecourse) {
                    $sourcecourses[(int) $sourcecourse] = true;
                    try {
                        $sourcecm = get_fast_modinfo((int) $sourcecourse)->get_cm((int) $origin->sourcecmid);
                    } catch (\moodle_exception $e) {
                        $sourcecm = null;
                    }
                }
            }
            $row = (object) ['cm' => $cm, 'origin' => $origin, 'sourcecm' => $sourcecm, 'checks' => []];

            // Tool details.
            $tool = tool_details::get((int) $cmid);
            $hastool = (int) $tool->timemodified > 0 || trim($tool->toolversion) !== '';
            $sourcetool = $sourcecm ? tool_details::get((int) $sourcecm->id) : null;
            $sourcehastool = $sourcetool && ((int) $sourcetool->timemodified > 0 || trim($sourcetool->toolversion) !== '');
            $row->checks['tool'] = $hastool
                ? [self::OK, $str('rollovertoolversion', trim($tool->toolversion) !== '' ? $tool->toolversion : '-')]
                : [$sourcehastool ? self::MISSING : self::WARN, $str('rollovernotool')];

            // Pre-use review.
            $status = validation::tool_status((int) $cmid);
            $row->checks['review'] = [$status->status === 'reviewed' ? self::OK
                : ($status->status === 'none' ? self::MISSING : self::WARN), $status->line];

            // Competency links (against the source).
            $links = $DB->count_records('competency_modulecomp', ['cmid' => $cmid]);
            $sourcelinks = $sourcecm ? $DB->count_records('competency_modulecomp', ['cmid' => $sourcecm->id]) : null;
            $row->checks['links'] = [$sourcelinks !== null && $links < $sourcelinks ? self::MISSING : self::OK,
                $sourcelinks !== null ? $str('rolloverof', (object) ['n' => $links, 'of' => $sourcelinks]) : (string) $links];

            // Checklist item mappings (checklists only).
            if ($cm->modname === 'checklist') {
                $maps = $DB->count_records(checklist_mappings::TABLE, ['cmid' => $cmid]);
                $sourcemaps = $sourcecm ? $DB->count_records(checklist_mappings::TABLE, ['cmid' => $sourcecm->id]) : null;
                $row->checks['checklist'] = [$sourcemaps !== null && $maps < $sourcemaps ? self::MISSING
                    : ($maps ? self::OK : self::WARN),
                    $sourcemaps !== null ? $str('rolloverof', (object) ['n' => $maps, 'of' => $sourcemaps]) : (string) $maps];
            }
            // Task mappings (assignments with tasks, here or in the source).
            if ($cm->modname === 'assign') {
                $maps = assignment_tasks::count((int) $cmid);
                $sourcemaps = $sourcecm ? assignment_tasks::count((int) $sourcecm->id) : 0;
                if ($maps || $sourcemaps) {
                    $row->checks['checklist'] = [$maps < $sourcemaps ? self::MISSING : self::OK, $sourcemaps
                        ? $str('rolloverof', (object) ['n' => $maps, 'of' => $sourcemaps]) : (string) $maps];
                }
            }
            $row->status = self::worst(array_column($row->checks, 0));
            $result->counts[$row->status]++;
            $result->rows[(int) $cmid] = $row;
        }
        foreach (array_keys($sourcecourses) as $sourceid) {
            $result->sources[$sourceid] = format_string((string) $DB->get_field('course', 'shortname', ['id' => $sourceid]));
        }

        // The course's RA and LLN default for everyone, where reasonable adjustments are recorded.
        $result->default = null;
        if (!reasonable_adjustments::enabled_for_context(\context_course::instance($courseid))) {
            return $result;
        }
        $contextid = (int) \context_course::instance($courseid)->id;
        $has = $DB->record_exists(declaration_defaults::TABLE, ['contextid' => $contextid, 'userid' => 0]);
        $sourcehas = false;
        foreach (array_keys($sourcecourses) as $sourceid) {
            $sourcehas = $sourcehas || $DB->record_exists(declaration_defaults::TABLE, [
                'contextid' => \context_course::instance($sourceid)->id, 'userid' => 0]);
        }
        $result->default = [$has ? self::OK : ($sourcehas ? self::MISSING : self::WARN),
            $str($has ? 'rolloverdefaultset' : 'rolloverdefaultnone')];
        $result->counts[$result->default[0]]++;
        return $result;
    }

    /**
     * The worst of some statuses.
     *
     * @param string[] $statuses
     * @return string
     */
    public static function worst(array $statuses): string {
        if (in_array(self::MISSING, $statuses, true)) {
            return self::MISSING;
        }
        return in_array(self::WARN, $statuses, true) ? self::WARN : self::OK;
    }
}
