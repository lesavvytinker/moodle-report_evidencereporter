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
 * LMS to SMS reconciliation: upload a results file from the student management system and compare it with Moodle's
 * unit results, learner by learner and unit by unit.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use report_evidencereporter\local\dates;
use report_evidencereporter\local\reconciliation;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$download = optional_param('download', '', PARAM_ALPHA);
$template = optional_param('template', 0, PARAM_BOOL);
$runid = optional_param('run', 0, PARAM_INT);

admin_externalpage_setup('report_evidencereporter_reconcile');
require_capability('report/evidencereporter:reconcile', context_system::instance());
$str = fn($key, $a = null) => terms::str($key, $a);
$url = new moodle_url('/report/evidencereporter/reconcile.php');
$PAGE->set_url($url);

$columns = fn() => [$str('recstatus'), $str('reclearnerid'), get_string('name'), $str('recunit'), $str('recsmsoutcome'),
    $str('recsmsdate'), $str('recmoodleoutcome'), $str('recmoodlecode'), $str('recrated'), $str('recline')];
$cells = fn($line) => [
    $str('recstatus_' . $line->status),
    $line->learnerkey,
    $line->name,
    $line->unitcode,
    $line->smsoutcome,
    $line->smsdate,
    $line->moodleoutcome,
    $line->moodlecode,
    $line->rated ? dates::datetime((int) $line->rated) : '',
    $line->smsline ?: '',
];

// A template for the SMS's custom report: the headings found automatically, with an example row.
if ($template) {
    $code = \report_evidencereporter\local\sms_export::code('competent');
    $continuing = \report_evidencereporter\local\sms_export::code('continuing');
    send_file(
        "Learner ID,Unit code,Outcome,Date\r\nS0001,CHCCCS007,{$code},2027-03-31\r\nS0001,CHCLEG001,{$continuing},\r\n",
        clean_filename($str('reconcile') . ' template.csv'),
        0,
        0,
        true,
        true,
        'text/csv'
    );
}

// Download a run's results (kept for this session only).
if ($download && $runid) {
    $lines = $SESSION->report_evidencereporter_rec[$runid] ?? null;
    if ($lines === null) {
        redirect($url, $str('recexpired'), null, \core\output\notification::NOTIFY_WARNING);
    }
    \report_evidencereporter\local\pdf_document::download_data(
        clean_filename($str('reconcile') . ' ' . userdate(time(), '%Y-%m-%d')),
        $download,
        $columns(),
        new ArrayIterator(array_map($cells, $lines))
    );
    exit;
}

$form = new report_evidencereporter\form\reconcile_form($url);
$defaults = ['categoryid' => (int) get_user_preferences('report_evidencereporter_reccategory', 0),
    'matchfield' => get_user_preferences('report_evidencereporter_recmatch', 'idnumber')];
foreach (reconciliation::ROLES as $role) {
    $defaults['heading_' . $role] = get_user_preferences('report_evidencereporter_rech_' . $role, '');
}
$form->set_data($defaults);

$output = '';
if ($data = $form->get_data()) {
    $content = (string) $form->get_file_content('smsfile');
    $filename = (string) $form->get_new_filename('smsfile');
    $headings = [];
    foreach (reconciliation::ROLES as $role) {
        $headings[$role] = trim((string) ($data->{'heading_' . $role} ?? ''));
        set_user_preference('report_evidencereporter_rech_' . $role, $headings[$role]);
    }
    set_user_preference('report_evidencereporter_reccategory', (int) $data->categoryid);
    set_user_preference('report_evidencereporter_recmatch', $data->matchfield);

    [$rows, $found, $errors] = reconciliation::read_csv($content, $headings);
    if ($errors) {
        $output .= $OUTPUT->notification(implode('<br>', array_map('s', $errors)), 'error', false);
    } else if (!$rows) {
        $output .= $OUTPUT->notification($str('recnorows'), 'warning', false);
    } else {
        $lines = reconciliation::compare($rows, (int) $data->categoryid, (string) $data->matchfield);
        $totals = reconciliation::totals($lines);
        $id = reconciliation::log_run((int) $data->categoryid, $filename, $content, $totals);
        $SESSION->report_evidencereporter_rec = [$id => $lines];

        $output .= $OUTPUT->heading($str('recresults'), 3);
        $output .= html_writer::tag('p', s($str('recread', (object) ['rows' => count($rows), 'file' => $filename,
            'columns' => implode(', ', array_map(
                fn($role, $heading) => $str('reccolumn_' . $role) . ': ' . $heading,
                array_keys($found),
                $found
            ))])));
        $items = '';
        foreach ($totals as $status => $count) {
            $class = $count && $status !== reconciliation::MATCH ? 'fw-bold' : '';
            $items .= html_writer::tag('li', html_writer::span(s($str('recstatus_' . $status)) . ': ' . $count, $class)
                . html_writer::div(s($str('recstatus_' . $status . '_help')), 'small text-muted'));
        }
        $output .= html_writer::tag('ul', $items, ['class' => 'list-unstyled d-grid gap-2 my-3']);

        $issues = array_values(array_filter($lines, fn($l) => $l->status !== reconciliation::MATCH));
        if (!$issues) {
            $output .= $OUTPUT->notification($str('recallmatch'), 'success', false);
        } else {
            $table = new html_table();
            $table->attributes['class'] = 'table table-sm generaltable';
            $table->head = $columns();
            foreach ($issues as $line) {
                $row = array_map('s', $cells($line));
                if ($line->userid && $line->unitid) {
                    $row[2] = html_writer::link(new moodle_url(
                        '/report/evidencereporter/print.php',
                        ['userid' => $line->userid, 'scope' => 'unit', 'competencyid' => $line->unitid]
                    ), s($line->name));
                }
                $tr = new html_table_row($row);
                if (in_array($line->status, [reconciliation::SMSONLY, reconciliation::DIFFERENT], true)) {
                    $tr->attributes['class'] = 'table-warning';
                }
                $table->data[] = $tr;
            }
            $output .= sticky_table::render($table);
        }
        $output .= $OUTPUT->download_dataformat_selector(
            $str('recdownload'),
            $url->out(false),
            'download',
            ['run' => $id]
        );
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('reconcile'));
echo html_writer::tag('p', $str('reconcileintro'));
echo html_writer::tag(
    'details',
    html_writer::tag('summary', s($str('rechowto')), ['class' => 'fw-bold']) . html_writer::div(
        $str('rechowto_body') . html_writer::tag('p', html_writer::link(
            new moodle_url('/report/evidencereporter/reconcile.php', ['template' => 1]),
            $str('rechowtotemplate')
        )),
        'mt-3'
    ),
    ['class' => 'border rounded p-3 my-3']
);
echo $output;
echo html_writer::div('', 'my-4');
$form->display();

// Past runs.
$runs = reconciliation::get_runs();
if ($runs) {
    echo html_writer::div('', 'my-4');
    echo $OUTPUT->heading($str('recruns'), 3);
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm generaltable';
    $table->head = [$str('exportwhen'), $str('recby'), $str('reccategory'), $str('recfile'), 'SHA-256'];
    foreach (reconciliation::STATUSES as $status) {
        $table->head[] = $str('recstatus_' . $status);
    }
    foreach ($runs as $run) {
        $user = $run->userid ? core_user::get_user($run->userid) : null;
        $category = $run->categoryid ? core_course_category::get($run->categoryid, IGNORE_MISSING, true) : null;
        $runtotals = json_decode((string) $run->totals, true) ?: [];
        $row = [
            dates::datetime((int) $run->timecreated),
            $user ? s(fullname($user)) : '',
            $run->categoryid ? ($category ? s($category->get_formatted_name()) : '-') : s($str('recallcourses')),
            s($run->filename),
            html_writer::tag('code', s(substr($run->sha256, 0, 12)) . '…', ['title' => $run->sha256, 'class' => 'small']),
        ];
        foreach (reconciliation::STATUSES as $status) {
            $row[] = (int) ($runtotals[$status] ?? 0);
        }
        $table->data[] = $row;
    }
    echo sticky_table::render($table);
}
echo $OUTPUT->footer();
