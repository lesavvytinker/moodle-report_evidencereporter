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
 * Install steps.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * After install: grades learners can see now stay visible (assessments already graded aren't held), and the status
 * change log is filled in from the history already in Moodle.
 *
 * @return bool
 */
function xmldb_report_evidencereporter_install() {
    \report_evidencereporter\local\release_hold::exempt_graded();
    set_config('newrulesfrom', time(), 'report_evidencereporter');
    set_config('watchfrom', time(), 'report_evidencereporter');
    set_config('archivefrom', time(), 'report_evidencereporter');
    \core\task\manager::queue_adhoc_task(new \report_evidencereporter\task\backfill_status_log(), true);
    return true;
}
