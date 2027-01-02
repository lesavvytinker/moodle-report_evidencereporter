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
 * Export register: every evidence pack, bulk download and sample download made, with who made it, what it covered,
 * how it was redacted and its SHA-256 checksum; who it was sent to; and a check that a file is exactly one exported.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use report_evidencereporter\local\dates;
use report_evidencereporter\local\exports;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$action = optional_param('action', '', PARAM_ALPHA);
$type = optional_param('type', '', PARAM_ALPHA);
$days = optional_param('days', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);

admin_externalpage_setup('report_evidencereporter_exports');
$context = context_system::instance();
require_capability('report/evidencereporter:viewexports', $context);
$str = fn($key, $a = null) => terms::str($key, $a);
$params = array_filter(['type' => $type, 'days' => $days]);
$url = new moodle_url('/report/evidencereporter/exports.php', $params);
$PAGE->set_url($url);
$filters = ['type' => $type, 'from' => $days ? time() - $days * DAYSECS : 0];

// Who it was sent to.
if ($action === 'note') {
    $id = required_param('id', PARAM_INT);
    $entry = $DB->get_record(exports::TABLE, ['id' => $id], '*', MUST_EXIST);
    $form = new \report_evidencereporter\form\export_note_form(new moodle_url('/report/evidencereporter/exports.php', $params));
    $form->set_data(['id' => $id, 'sentto' => $entry->sentto]);
    if ($form->is_cancelled()) {
        redirect($url);
    } else if ($data = $form->get_data()) {
        exports::set_sent_to($id, (string) $data->sentto);
        redirect($url, $str('exportnotesaved'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('exportsentto'));
    echo html_writer::tag('p', s($entry->filename . ' · ' . dates::datetime((int) $entry->timecreated)));
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

// Download the register.
if ($download) {
    $rows = array_map(fn($entry) => exports::row($entry), exports::get_all($filters));
    $columns = array_keys(exports::row((object) ['timecreated' => 0, 'userid' => 0, 'type' => exports::TYPE_PACK,
        'learnerid' => 0, 'learners' => 0, 'description' => '', 'redactname' => 0, 'redactusername' => 0,
        'redactstaff' => 0, 'includefeedback' => 0, 'filename' => '', 'filesize' => 0, 'sha256' => '',
        'manifestsha256' => '', 'sentto' => '']));
    \report_evidencereporter\local\pdf_document::download_data(
        clean_filename($str('exportregister') . ' ' . userdate(time(), '%Y-%m-%d')),
        $download,
        $columns,
        new ArrayIterator(array_map('array_values', $rows))
    );
    exit;
}

// Check a file.
$checkform = new \report_evidencereporter\form\export_check_form($url);
$checkresult = '';
if ($data = $checkform->get_data()) {
    $dir = make_request_directory();
    $path = $dir . '/check';
    $checkform->save_file('file', $path, true);
    $sha = hash_file('sha256', $path);
    $matches = exports::find_file($path);
    if ($matches) {
        $items = '';
        foreach ($matches as $entry) {
            $row = exports::row($entry);
            $items .= html_writer::tag('li', s($str('exportcheckmatch', (object) [
                'when' => $row[$str('exportwhen')],
                'by' => $row[$str('exportby')],
                'file' => $entry->filename,
                'sentto' => $entry->sentto !== null && $entry->sentto !== '' ? $entry->sentto : $str('exportnotrecorded'),
            ])));
        }
        $checkresult = $OUTPUT->notification($str('exportcheckfound', $sha) . html_writer::tag('ul', $items), 'success', false);
    } else {
        $checkresult = $OUTPUT->notification($str('exportchecknotfound', $sha), 'warning', false);
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('exportregister'));
echo html_writer::tag('p', $str('exportregisterintro'));
echo $checkresult;
$checkform->display();

// Filters.
$typeoptions = ['' => $str('exportalltypes')];
foreach (exports::TYPES as $t) {
    $typeoptions[$t] = $str('exporttype_' . $t);
}
$dayoptions = [0 => $str('exportanytime'), 30 => $str('exportlastdays', 30), 90 => $str('exportlastdays', 90),
    365 => $str('exportlastdays', 365)];
echo html_writer::start_div('d-flex flex-wrap gap-3 align-items-center my-4');
echo $OUTPUT->single_select(
    new moodle_url($url, ['type' => null]),
    'type',
    $typeoptions,
    $type,
    null,
    null,
    ['label' => $str('exporttype')]
);
echo $OUTPUT->single_select(
    new moodle_url($url, ['days' => null]),
    'days',
    $dayoptions,
    $days,
    null,
    null,
    ['label' => $str('exportwhen')]
);
echo html_writer::end_div();

$entries = exports::get_all($filters);
if (!$entries) {
    echo $OUTPUT->notification($str('exportnone'), 'info', false);
} else {
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm generaltable';
    $table->head = [$str('exportwhen'), $str('exportby'), $str('exporttype'), $str('exportlearner'), $str('exportcovers'),
        $str('exportredaction'), $str('exportfile'), 'SHA-256', $str('exportsentto')];
    foreach ($entries as $entry) {
        $row = exports::row($entry);
        $noteurl = new moodle_url('/report/evidencereporter/exports.php', $params + ['action' => 'note', 'id' => $entry->id]);
        $sentto = ($entry->sentto !== null && $entry->sentto !== '' ? s($entry->sentto) . '<br>' : '')
            . html_writer::link($noteurl, $str($entry->sentto ? 'exportnoteedit' : 'exportnoteadd'), ['class' => 'small']);
        $table->data[] = [
            $row[$str('exportwhen')],
            s($row[$str('exportby')]),
            s($row[$str('exporttype')]),
            s($row[$str('exportlearner')]),
            s($row[$str('exportcovers')]),
            s($row[$str('exportredaction')]) . '<br><span class="small text-muted">' . s($str('includefeedback')) . ': '
                . s($row[$str('includefeedback')]) . '</span>',
            s($row[$str('exportfile')]),
            html_writer::tag('code', s(substr($entry->sha256, 0, 12)) . '…', ['title' => $entry->sha256, 'class' => 'small']),
            $sentto,
        ];
    }
    echo sticky_table::render($table);
    echo $OUTPUT->download_dataformat_selector($str('exportdownload'), $url->out_omit_querystring(), 'download', $params);
}
echo $OUTPUT->footer();
