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
 * Web services: observation sessions on checklists, for the Moodle app.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'report_evidencereporter_observe_start' => [
        'classname' => \report_evidencereporter\external\observe_start::class,
        'description' => 'Start an observation session on a checklist, for a group or one learner.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/checklist:updateother, report/evidencereporter:marking',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'report_evidencereporter_observe_update' => [
        'classname' => \report_evidencereporter\external\observe_update::class,
        'description' => 'Mark, comment on or finish an observation session.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/checklist:updateother, report/evidencereporter:marking',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
];
