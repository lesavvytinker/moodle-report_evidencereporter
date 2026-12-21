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
 * Moodle app support: an "Observe learners" tab in courses where the user can observe on a checklist.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$addons = [
    'report_evidencereporter' => [
        'handlers' => [
            'observe' => [
                'delegate' => 'CoreCourseOptionsDelegate',
                'init' => 'mobile_init',
                'method' => 'mobile_course_view',
                'displaydata' => [
                    'title' => 'obstitle',
                    'class' => 'report-evidencereporter-observe',
                ],
                'priority' => 300,
            ],
        ],
        'lang' => [
            ['obstitle', 'report_evidencereporter'],
            ['obssavefailed', 'report_evidencereporter'],
        ],
    ],
];
