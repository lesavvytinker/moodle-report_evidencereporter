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
 * Rollover check: after restoring a course for the next intake, has everything the suite needs come across?
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use report_evidencereporter\local\rollover;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$courseid = required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
terms::use_course((int) $course->id);
$context = context_course::instance($course->id);
require_capability('moodle/course:update', $context);

$str = fn($key, $a = null) => terms::str($key, $a);
$url = new moodle_url('/report/evidencereporter/rollover.php', ['courseid' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');
$PAGE->set_title($str('rollovertitle') . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));

$check = rollover::check((int) $course->id);
$badge = function (string $status) use ($str): string {
    $classes = [rollover::OK => 'bg-success', rollover::WARN => 'bg-warning text-dark', rollover::MISSING => 'bg-danger'];
    return html_writer::span($str('rolloverstatus_' . $status), 'badge ' . $classes[$status]);
};

echo $OUTPUT->header();
echo $OUTPUT->heading($str('rollovertitle'));
echo html_writer::tag('p', $str('rolloverintro'));
echo html_writer::tag('p', $check->sources
    ? $str('rolloversources', implode(', ', $check->sources))
    : $str('rollovernosources'), ['class' => 'text-muted']);

$summary = $check->counts[rollover::MISSING] ? 'rolloversummary_missing'
    : ($check->counts[rollover::WARN] ? 'rolloversummary_warn' : 'rolloversummary_ok');
echo $OUTPUT->notification($str($summary, (object) $check->counts), $check->counts[rollover::MISSING] ? 'error'
    : ($check->counts[rollover::WARN] ? 'warning' : 'success'), false);

if ($check->default) {
    $table = new html_table();
    $table->attributes['class'] = 'generaltable';
    $table->data[] = [html_writer::tag('strong', $str('rolloverdefault')), s($check->default[1]), $badge($check->default[0])];
    echo sticky_table::render($table);
}

$table = new html_table();
$table->head = [$str('rolloverassessment'), $str('rollovercopiedfrom'), $str('rollovertool'), $str('rolloverreview'),
    $str('rolloverlinks'), $str('rolloverchecklist'), get_string('status')];
$table->attributes['class'] = 'generaltable';
$cell = fn(array $row, string $key) => isset($row[$key]) ? s($row[$key][1]) . ' ' . $badge($row[$key][0]) : '-';
foreach ($check->rows as $row) {
    $table->data[] = [
        html_writer::link($row->cm->url, $row->cm->get_formatted_name()),
        $row->sourcecm ? html_writer::link($row->sourcecm->url, s(format_string($row->sourcecm->get_course()->shortname)))
            : s($row->origin ? $str('rolloversourcegone') : $str('rollovernew')),
        $cell($row->checks, 'tool'),
        $cell($row->checks, 'review'),
        $cell($row->checks, 'links'),
        $cell($row->checks, 'checklist'),
        $badge($row->status),
    ];
}
echo $table->data ? sticky_table::render($table) : html_writer::tag('p', $str('rollovernoassessments'), ['class' => 'text-muted']);
echo html_writer::tag('p', $str('rolloverhelp'), ['class' => 'small text-muted']);
echo $OUTPUT->footer();
