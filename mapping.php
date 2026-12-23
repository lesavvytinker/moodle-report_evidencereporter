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
 * Mapping matrix: where each element and criterion of a unit is assessed in the course.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use report_evidencereporter\local\mapping_matrix;
use report_evidencereporter\local\marking;
use report_evidencereporter\local\scope;
use report_evidencereporter\local\terms;

$courseid = required_param('courseid', PARAM_INT);
$unitid = optional_param('unitid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);

$course = get_course($courseid);
require_login($course, false);
terms::use_course((int) $course->id);
$context = context_course::instance($course->id);
if (!mapping_matrix::can_view($context)) {
    require_capability('moodle/course:manageactivities', $context);
}
$str = fn($key, $a = null) => terms::str($key, $a);

$units = [];
foreach (marking::get_units((int) $course->id) as $unit) {
    $units[(int) $unit->id] = scope::unit_label($DB->get_record('competency', ['id' => $unit->id], 'id, shortname, idnumber'));
}
if (!isset($units[$unitid])) {
    $unitid = (int) array_key_first($units);
}
$url = new moodle_url('/report/evidencereporter/mapping.php', ['courseid' => $course->id, 'unitid' => $unitid]);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');
$PAGE->set_title($str('mmtitle') . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));

if ($unitid && $download) {
    $matrix = mapping_matrix::build((int) $course->id, $unitid);
    $name = clean_filename($str('mmtitle') . ' ' . ($matrix->unit->idnumber ?: $matrix->unit->shortname) . ' '
        . $course->shortname);
    if ($download === 'pdf') {
        send_file(
            mapping_matrix::pdf($matrix, format_string($course->fullname)),
            $name . '.pdf',
            0,
            0,
            true,
            true,
            'application/pdf'
        );
    }
    [$columns, $rows] = mapping_matrix::table($matrix);
    \core\dataformat::download_data($name, $download, $columns, new ArrayIterator($rows));
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('mmtitle'));
echo html_writer::tag('p', $str('mmintro'));
if (!$units) {
    echo $OUTPUT->notification($str('ctnounits'), 'warning', false);
    echo $OUTPUT->footer();
    exit;
}
echo html_writer::div($OUTPUT->single_select(
    new moodle_url('/report/evidencereporter/mapping.php', ['courseid' => $course->id]),
    'unitid',
    $units,
    $unitid,
    null,
    null,
    ['label' => $str('recunit')]
), 'my-3');
$matrix = mapping_matrix::build((int) $course->id, $unitid);
echo mapping_matrix::html($matrix);
if ($matrix->tasks) {
    echo html_writer::start_div('d-flex flex-wrap gap-3 align-items-end my-4');
    echo $OUTPUT->single_button(new moodle_url($url, ['download' => 'pdf']), $str('mmdownloadpdf'), 'get');
    echo $OUTPUT->download_dataformat_selector(
        $str('mmdownload'),
        $url->out_omit_querystring(),
        'download',
        ['courseid' => $course->id, 'unitid' => $unitid]
    );
    echo html_writer::end_div();
}
echo $OUTPUT->footer();
