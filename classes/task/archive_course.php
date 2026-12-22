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

namespace report_evidencereporter\task;

/**
 * Background task: archive one course (every learner's evidence packs), as the person who asked, or the main admin for
 * automatic archives.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class archive_course extends \core\task\adhoc_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskarchivecourse', 'report_evidencereporter');
    }

    /**
     * Make the archive.
     */
    public function execute(): void {
        global $DB;
        $data = $this->get_custom_data();
        $courseid = (int) ($data->courseid ?? 0);
        if (!$courseid || !$DB->record_exists('course', ['id' => $courseid])) {
            mtrace('Course ' . $courseid . ' no longer exists; skipping.');
            return;
        }
        $id = \report_evidencereporter\local\archives::build($courseid, (string) ($data->reason ?? 'manual'));
        mtrace('Archived course ' . $courseid . ' as archive ' . $id . '.');
    }
}
