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
 * Change history of a learner's assessment: every change to the grade and feedback (who, when, from what to what), and
 * the competency evidence log for the units it assesses, with changes made after sign-off flagged.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use report_evidencereporter\local\change_history;

$userid = required_param('userid', PARAM_INT);
$cmid = required_param('cmid', PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($cmid);
require_login($course, false);
\report_evidencereporter\local\terms::use_course((int) $course->id);
if (!change_history::can_view($cm)) {
    require_capability('moodle/grade:viewall', context_course::instance($course->id));
}
$user = core_user::get_user($userid, '*', MUST_EXIST);
if (
    !is_enrolled(context_course::instance($course->id), $user, '', false)
        && !$DB->record_exists('grade_grades_history', ['userid' => $userid])
) {
    throw new moodle_exception('invaliduser');
}
$url = new moodle_url('/report/evidencereporter/history.php', ['userid' => $userid, 'cmid' => $cmid]);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');
$title = get_string('historytitle', 'report_evidencereporter');
$PAGE->set_title($title . ': ' . fullname($user) . ': ' . $cm->get_formatted_name());
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo change_history::html($userid, $cm);
echo $OUTPUT->footer();
