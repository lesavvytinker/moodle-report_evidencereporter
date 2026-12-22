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
 * Scheduled task: archive courses that ended the set number of days ago, and carry on with unfinished archives (each
 * in its own background task).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class archive_ended extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskarchiveended', 'report_evidencereporter');
    }

    /**
     * Queue the archives.
     */
    public function execute(): void {
        mtrace('Carrying on with ' . \report_evidencereporter\local\archives::resume_unfinished() . ' unfinished archives.');
        mtrace('Queued ' . \report_evidencereporter\local\archives::queue_due() . ' course archives.');
    }
}
