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
 * Map an assignment's tasks to competencies: which task shows which criterion.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use report_evidencereporter\form\task_map_form;
use report_evidencereporter\local\assignment_tasks;
use report_evidencereporter\local\checklist_mappings;
use report_evidencereporter\local\terms;

$cmid = required_param('cmid', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'assign');
require_login($course, false, $cm);
terms::use_course((int) $course->id);
require_capability(assignment_tasks::CAPABILITY, $cm->context);
require_capability('moodle/course:manageactivities', $cm->context);

$str = fn($key, $a = null) => terms::str($key, $a);
$url = new moodle_url('/report/evidencereporter/taskmap.php', ['cmid' => $cmid]);
$PAGE->set_url($url);
$PAGE->set_title($str('taskmap') . ': ' . $cm->get_formatted_name());
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_secondary_active_tab('modulepage');

// What was linked, as a message.
$linkedmessage = fn(array $ids) => $ids
    ? ' ' . $str('tasklinked', implode(', ', checklist_mappings::labels($ids))) : '';

if (optional_param('link', 0, PARAM_BOOL) && data_submitted() && confirm_sesskey()) {
    redirect($url, trim($linkedmessage(assignment_tasks::link($cmid))), null, \core\output\notification::NOTIFY_SUCCESS);
}

$tasks = array_values(assignment_tasks::get($cmid));
$options = assignment_tasks::options((int) $course->id, $cmid);
$form = new task_map_form($url, ['count' => count($tasks), 'tasks' => $tasks, 'options' => $options]);
$defaults = ['cmid' => $cmid];
foreach ($tasks as $i => $task) {
    $defaults["taskid[{$i}]"] = $task->id;
    $defaults["taskname[{$i}]"] = $task->name;
    $defaults["taskcomps[{$i}]"] = $task->competencyids;
    $defaults["taskplace[{$i}]"] = $i + 1;
}
$form->set_data($defaults);
if ($form->is_cancelled()) {
    redirect($cm->url);
}
if ($options && ($data = $form->get_data())) {
    $rows = task_map_form::rows($data);
    foreach ($rows as &$row) {
        $row['competencyids'] = array_intersect($row['competencyids'], array_keys($options));
    }
    unset($row);
    $linked = assignment_tasks::save($cmid, $rows);
    redirect($url, $str('clmapsaved') . $linkedmessage($linked), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('taskmap') . ': ' . $cm->get_formatted_name());
echo html_writer::tag('p', $str('taskmapintro'));
if (!$options) {
    echo $OUTPUT->notification($str('tasknocompetencies'), \core\output\notification::NOTIFY_WARNING);
} else {
    // What doesn't add up between the tasks and the assignment's own competencies.
    foreach (assignment_tasks::problems($cmid) as $key => $problem) {
        echo $OUTPUT->notification($problem, \core\output\notification::NOTIFY_WARNING, false);
        if ($key === 'tasknotlinked') {
            echo html_writer::div($OUTPUT->single_button(
                new moodle_url($url, ['link' => 1]),
                $str('tasklinknow'),
                'post'
            ), 'mb-3');
        }
    }
    // The instructions learners see, to map from.
    if (($instructions = assignment_tasks::instructions($cm)) !== '') {
        $heading = get_string('activityeditor', 'mod_assign');
        echo html_writer::tag('details', html_writer::tag('summary', $heading)
            . html_writer::div($instructions, 'er-taskinstructions-text', ['tabindex' => 0, 'role' => 'region',
                'aria-label' => $heading]), ['class' => 'er-taskinstructions', 'open' => 'open']);
    }
    $form->display();
}
echo $OUTPUT->footer();
