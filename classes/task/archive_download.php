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

use report_evidencereporter\local\archives;
use report_evidencereporter\local\notifications;
use report_evidencereporter\local\terms;

/**
 * Background task: prepare a download of a whole course archive, in parts, then tell the person who asked.
 *
 * Runs as that person (set with set_userid() when queued).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class archive_download extends \core\task\adhoc_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskarchivedownload', 'report_evidencereporter');
    }

    /**
     * Make the parts and send the notification.
     */
    public function execute(): void {
        global $USER;
        $archive = archives::get((int) ($this->get_custom_data()->archiveid ?? 0));
        if (!$archive) {
            mtrace('The archive no longer exists; skipping.');
            return;
        }
        // Permission may have been removed since the request was queued.
        if (!has_capability(archives::CAPABILITY, \context_system::instance())) {
            mtrace('Requester no longer has ' . archives::CAPABILITY . '; skipping.');
            return;
        }
        $files = archives::build_download((int) $archive->id);
        mtrace('Made ' . count($files) . ' file(s).');

        $str = fn($k, $a = null) => terms::str($k, $a);
        $url = new \moodle_url('/report/evidencereporter/archives.php', ['id' => $archive->id]);
        $size = array_sum(array_map(fn($f) => (int) $f->get_filesize(), $files));
        notifications::send_email(
            'handoff',
            'archivedownload',
            (int) $USER->id,
            ['course' => $archive->coursename, 'days' => archives::DOWNLOAD_DAYS],
            [
                [$str('archivecourse'), $archive->coursename],
                [$str('archivefiles'), count($files) . ' (' . display_size($size) . ')'],
                [$str('emaill_download'), $url],
            ],
            $url,
            $str('archive')
        );
    }
}
