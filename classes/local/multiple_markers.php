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
 * Assignments marked by more than one marker (Moodle 5.2 and later): each marker's own mark, who's still to mark, and how
 * the final grade comes from them. Earlier versions of Moodle keep one grade and one marker, so there's nothing to read.
 *
 * Moodle keeps one feedback comment for the grade, shared by the markers, so comments can't be shown marker by marker.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class multiple_markers {
    /**
     * Does this version of Moodle keep separate marks?
     *
     * @return bool
     */
    public static function supported(): bool {
        global $DB;
        return $DB->get_manager()->table_exists('assign_mark');
    }

    /**
     * How many markers mark each learner's work in an assignment.
     *
     * @param stdClass $assign The assign record
     * @return int 1 unless the assignment uses multiple markers
     */
    public static function count(stdClass $assign): int {
        return !empty($assign->markingworkflow) && !empty($assign->markingallocation) && self::supported()
            ? max(1, (int) ($assign->markercount ?? 1)) : 1;
    }

    /**
     * How the final grade comes from the marks, e.g. "Average of the marks, rounded up".
     *
     * @param stdClass $assign The assign record
     * @return string
     */
    public static function method_text(stdClass $assign): string {
        $method = (string) ($assign->multimarkmethod ?? '');
        if ($method !== 'maximum' && $method !== 'average') {
            return get_string('markersmethod_manual', 'report_evidencereporter');
        }
        $text = get_string('markersmethod_' . $method, 'report_evidencereporter');
        $rounding = [1 => 'natural', 2 => 'down', 3 => 'up'][(int) ($assign->multimarkrounding ?? 0)] ?? '';
        return $method === 'average' && $rounding !== ''
            ? $text . ', ' . get_string('markersrounding_' . $rounding, 'report_evidencereporter') : $text;
    }

    /**
     * Has a marker given a mark (rather than only saved a stage of the marking workflow)?
     *
     * @param mixed $mark
     * @return bool
     */
    private static function is_mark(mixed $mark): bool {
        return $mark !== null && (float) $mark >= 0;
    }

    /**
     * Each marker's mark for one graded attempt.
     *
     * @param int $gradeid assign_grades ID
     * @param int $gradeitemid To show the marks the way the gradebook does
     * @return stdClass|null Null when there's only one marker, or: count (markers needed), done, method (text), markers:
     *                       userid, name, mark (text, '' when not marked yet), time, allocated (bool: still allocated)
     */
    public static function get(int $gradeid, int $gradeitemid): ?stdClass {
        global $DB;
        if (!self::supported()) {
            return null;
        }
        $grade = $DB->get_record('assign_grades', ['id' => $gradeid], 'id, assignment, userid');
        $assign = $grade ? $DB->get_record('assign', ['id' => $grade->assignment]) : null;
        if (!$assign || self::count($assign) < 2) {
            return null;
        }
        $markers = [];
        foreach (
            $DB->get_records(
                'assign_allocated_marker',
                ['assignment' => $assign->id, 'student' => $grade->userid],
                'id'
            ) as $allocated
        ) {
            $markers[(int) $allocated->marker] = (object) ['allocated' => true, 'mark' => '', 'time' => 0];
        }
        $done = 0;
        foreach ($DB->get_records('assign_mark', ['gradeid' => $gradeid], 'id') as $mark) {
            if (!self::is_mark($mark->mark)) {
                continue;
            }
            $marker = $markers[(int) $mark->marker] ?? (object) ['allocated' => false];
            $marker->mark = $gradeitemid ? activity_grade::format_value($gradeitemid, (float) $mark->mark)
                : format_float((float) $mark->mark, 2);
            $marker->time = (int) $mark->timemodified;
            $markers[(int) $mark->marker] = $marker;
            $done += $marker->allocated ? 1 : 0;
        }
        foreach ($markers as $userid => $marker) {
            $user = \core_user::get_user($userid);
            $marker->userid = $userid;
            $marker->name = $user ? fullname($user, has_capability('moodle/site:viewfullnames', \context_system::instance()))
                : get_string('unknownuser');
        }
        return (object) ['count' => self::count($assign), 'done' => $done, 'method' => self::method_text($assign),
            'markers' => array_values($markers)];
    }

    /**
     * One line for each marker: "Asha Assessor: 70.00 / 100.00, 3/3/27", or "not marked yet".
     *
     * @param stdClass $details From {@see self::get()}
     * @param identity|null $identity Redaction
     * @return string[]
     */
    public static function lines(stdClass $details, ?identity $identity = null): array {
        return array_map(function ($marker) use ($identity) {
            $name = $identity ? $identity->staff($marker->name) : $marker->name;
            $text = $marker->mark !== '' ? $marker->mark . ', ' . dates::date($marker->time)
                : get_string('markersnotyet', 'report_evidencereporter');
            return $name . ': ' . $text . ($marker->allocated ? ''
                : ' (' . get_string('markersnolonger', 'report_evidencereporter') . ')');
        }, $details->markers);
    }

    /**
     * How far marking has got, for the marking page.
     *
     * @param stdClass $assign The assign record
     * @param int[] $gradeids userid => assign_grades ID (0 when there isn't one yet)
     * @return stdClass[] userid => count, done, mine (bool: the current user is one of the markers and has marked)
     */
    public static function progress(stdClass $assign, array $gradeids): array {
        global $DB, $USER;
        $count = self::count($assign);
        if ($count < 2 || !$gradeids) {
            return [];
        }
        $allocated = [];
        [$insql, $params] = $DB->get_in_or_equal(array_keys($gradeids));
        $params[] = $assign->id;
        foreach ($DB->get_records_select('assign_allocated_marker', "student $insql AND assignment = ?", $params) as $row) {
            $allocated[(int) $row->student][(int) $row->marker] = true;
        }
        $marks = [];
        if ($withgrade = array_filter($gradeids)) {
            [$insql, $params] = $DB->get_in_or_equal(array_values($withgrade));
            foreach ($DB->get_records_select('assign_mark', "gradeid $insql", $params) as $row) {
                if (self::is_mark($row->mark)) {
                    $marks[(int) $row->gradeid][(int) $row->marker] = true;
                }
            }
        }
        $result = [];
        foreach ($gradeids as $userid => $gradeid) {
            $done = array_intersect_key($marks[$gradeid] ?? [], $allocated[$userid] ?? []);
            $result[$userid] = (object) ['count' => $count, 'done' => count($done), 'mine' => isset($done[(int) $USER->id])];
        }
        return $result;
    }

    /**
     * Everyone who gave a learner a mark in an assessment (any attempt).
     *
     * @param int $cmid
     * @param int $userid
     * @return int[] User IDs
     */
    public static function marker_ids(int $cmid, int $userid): array {
        global $DB;
        if (!$cmid || !self::supported()) {
            return [];
        }
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT mk.marker
               FROM {assign_mark} mk
               JOIN {assign_grades} g ON g.id = mk.gradeid
               JOIN {course_modules} cm ON cm.instance = g.assignment
               JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
              WHERE cm.id = ? AND g.userid = ? AND mk.mark >= 0",
            [$cmid, $userid]
        ));
    }

    /**
     * Did someone mark a learner in any assessment for a unit in a course?
     *
     * @param int $markerid
     * @param int $userid
     * @param int $courseid
     * @param int $competencyid The unit
     * @return bool
     */
    public static function marked_unit(int $markerid, int $userid, int $courseid, int $competencyid): bool {
        global $DB;
        if (!self::supported()) {
            return false;
        }
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {assign_mark} mk
               JOIN {assign_grades} g ON g.id = mk.gradeid
               JOIN {course_modules} cm ON cm.instance = g.assignment
               JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
               JOIN {competency_modulecomp} mc ON mc.cmid = cm.id
               JOIN {competency} c ON c.id = mc.competencyid
              WHERE mk.marker = :marker AND mk.mark >= 0 AND g.userid = :userid AND cm.course = :courseid
                    AND (c.id = :unitid OR " . $DB->sql_like('c.path', ':path') . ")",
            ['marker' => $markerid, 'userid' => $userid, 'courseid' => $courseid, 'unitid' => $competencyid,
                'path' => '%/' . $competencyid . '/%']
        );
    }
}
