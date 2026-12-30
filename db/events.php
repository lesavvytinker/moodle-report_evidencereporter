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
 * Event observers for Evidence Reporter.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\course_module_deleted',
        'callback' => '\report_evidencereporter\observer::course_module_deleted',
    ],
    // RA and LLN defaults set for a course or category go with it.
    [
        'eventname' => '\core\event\course_deleted',
        'callback' => '\report_evidencereporter\observer::context_deleted',
    ],
    [
        'eventname' => '\core\event\course_category_deleted',
        'callback' => '\report_evidencereporter\observer::context_deleted',
    ],
    // Attempt snapshots: a result saved, and feedback given outside the gradebook.
    [
        'eventname' => '\core\event\user_graded',
        'callback' => '\report_evidencereporter\observer::user_graded',
    ],
    [
        'eventname' => '\mod_forum\event\post_created',
        'callback' => '\report_evidencereporter\observer::forum_post',
    ],
    [
        'eventname' => '\mod_forum\event\post_updated',
        'callback' => '\report_evidencereporter\observer::forum_post',
    ],
    [
        'eventname' => '\mod_data\event\comment_created',
        'callback' => '\report_evidencereporter\observer::data_comment',
    ],
    [
        'eventname' => '\mod_checklist\event\teacher_checks_updated',
        'callback' => '\report_evidencereporter\observer::checklist_checks',
    ],
    [
        'eventname' => '\core\event\user_enrolment_created',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    [
        'eventname' => '\core\event\user_enrolment_updated',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    [
        'eventname' => '\core\event\user_enrolment_deleted',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    // With separate groups, grades are released group by group.
    [
        'eventname' => '\core\event\group_member_added',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    [
        'eventname' => '\core\event\group_member_removed',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    [
        'eventname' => '\core\event\group_deleted',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    [
        'eventname' => '\core\event\group_updated',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    [
        'eventname' => '\core\event\grouping_group_assigned',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    [
        'eventname' => '\core\event\grouping_group_unassigned',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    [
        'eventname' => '\core\event\role_assigned',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    [
        'eventname' => '\core\event\role_unassigned',
        'callback' => '\report_evidencereporter\observer::learners_changed',
    ],
    [
        'eventname' => '\core\event\grade_item_created',
        'callback' => '\report_evidencereporter\observer::grade_item_changed',
    ],
    [
        'eventname' => '\core\event\grade_item_updated',
        'callback' => '\report_evidencereporter\observer::grade_item_changed',
    ],
    [
        'eventname' => '\core\event\course_module_created',
        'callback' => '\report_evidencereporter\observer::course_module_updated',
    ],
    [
        'eventname' => '\core\event\course_module_updated',
        'callback' => '\report_evidencereporter\observer::course_module_updated',
    ],
    // Status change log (VET Information Standard).
    [
        'eventname' => '\core\event\user_enrolment_created',
        'callback' => '\report_evidencereporter\observer::status_enrolled',
    ],
    [
        'eventname' => '\core\event\user_enrolment_updated',
        'callback' => '\report_evidencereporter\observer::status_enrolment_updated',
    ],
    [
        'eventname' => '\core\event\course_viewed',
        'callback' => '\report_evidencereporter\observer::status_course_viewed',
    ],
    [
        'eventname' => '\core\event\competency_user_competency_rated_in_course',
        'callback' => '\report_evidencereporter\observer::status_rated',
    ],
];
