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
 * Map a checklist's items to competencies: which item shows which criterion.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use report_evidencereporter\local\checklist_mappings;
use report_evidencereporter\local\terms;

$cmid = required_param('cmid', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'checklist');
require_login($course, false, $cm);
terms::use_course((int) $course->id);
$coursecontext = context_course::instance($course->id);
require_capability(checklist_mappings::CAPABILITY, $coursecontext);

$str = fn($key, $a = null) => terms::str($key, $a);
$url = new moodle_url('/report/evidencereporter/checklistmap.php', ['cmid' => $cmid]);
$PAGE->set_url($url);
$PAGE->set_title($str('clmap') . ': ' . $cm->get_formatted_name());
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_secondary_active_tab('modulepage');

$items = checklist_mappings::items($cmid);
$options = checklist_mappings::course_options((int) $course->id);
$mapped = checklist_mappings::get_for_cm($cmid);
$form = new \report_evidencereporter\form\checklist_map_form($url, ['items' => $items, 'options' => $options]);
$defaults = ['cmid' => $cmid];
foreach ($items as $item) {
    if (!$item->isheading) {
        $defaults['item_' . $item->id] = $mapped[$item->id] ?? [];
    }
}
$form->set_data($defaults);
if ($form->is_cancelled()) {
    redirect($cm->url);
}
if ($data = $form->get_data()) {
    foreach ($items as $item) {
        if (!$item->isheading) {
            $chosen = array_intersect(array_map('intval', (array) ($data->{'item_' . $item->id} ?? [])), array_keys($options));
            checklist_mappings::set_item($cmid, $item->id, $chosen);
        }
    }
    redirect($url, $str('clmapsaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('clmap') . ': ' . $cm->get_formatted_name());
echo html_writer::tag('p', $str('clmapintro'));
if (!$items) {
    echo $OUTPUT->notification($str('clmapnoitems'), \core\output\notification::NOTIFY_INFO);
} else if (!$options) {
    echo $OUTPUT->notification($str('clmapnocompetencies'), \core\output\notification::NOTIFY_WARNING);
} else {
    // What doesn't add up: items mapped to competencies the checklist isn't linked to, and linked ones no item shows.
    $checks = checklist_mappings::checks($cmid);
    if ($checks->notlinked) {
        $labels = checklist_mappings::labels(array_keys($checks->notlinked));
        echo $OUTPUT->notification($str('clmapnotlinked', implode(', ', $labels)), \core\output\notification::NOTIFY_WARNING);
    }
    if ($checks->unmapped) {
        $labels = checklist_mappings::labels($checks->unmapped);
        echo $OUTPUT->notification($str('clmapunmapped', implode(', ', $labels)), \core\output\notification::NOTIFY_INFO);
    }
    $form->display();
}
echo $OUTPUT->footer();
