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

/**
 * Upgrade helpers.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Flag course archives made before the work submitted in group assignments was included (0.81.0).
 *
 * A finished archive stays as it is, flagged so it can be made again. An unfinished one gets every learner's packs made
 * again when it's carried on with. When the course is gone there's no telling whether it had group assignments.
 */
function report_evidencereporter_flag_group_archives(): void {
    global $DB;
    foreach ($DB->get_records('report_evidencereporter_arc') as $archive) {
        if ($archive->coursedeleted || !$DB->record_exists('course', ['id' => $archive->courseid])) {
            $DB->set_field('report_evidencereporter_arc', 'outdated', 2, ['id' => $archive->id]);
            continue;
        }
        $hasgroups = $DB->record_exists_sql(
            "SELECT 1
               FROM {assign} a
               JOIN {course_modules} cm ON cm.instance = a.id AND cm.course = a.course
               JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
               JOIN {competency_modulecomp} mc ON mc.cmid = cm.id
              WHERE a.course = ? AND a.teamsubmission = 1",
            [$archive->courseid]
        );
        if (!$hasgroups) {
            continue;
        }
        if ($archive->status === 'complete') {
            $DB->set_field('report_evidencereporter_arc', 'outdated', 1, ['id' => $archive->id]);
            continue;
        }
        $DB->set_field('report_evidencereporter_arc', 'attempts', 0, ['id' => $archive->id]);
        $DB->execute(
            "UPDATE {report_evidencereporter_arcu} SET failed = 1, status = ? WHERE archiveid = ?",
            [get_string('archiveredo', 'report_evidencereporter'), $archive->id]
        );
    }
}
