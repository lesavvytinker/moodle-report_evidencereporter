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
 * Add to a competency framework: upload a framework CSV and add only the competencies the framework doesn't have yet.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use report_evidencereporter\form\framework_add_form;
use report_evidencereporter\local\framework_additions;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

admin_externalpage_setup('report_evidencereporter_frameworkadd');
$str = fn($key, $a = null) => terms::str($key, $a);
$url = new moodle_url('/report/evidencereporter/frameworkadd.php');
$PAGE->set_url($url);
$PAGE->set_title($str('fwadd_title'));
$PAGE->set_heading($str('fwadd_title'));

if (!get_config('core_competency', 'enabled')) {
    throw new moodle_exception('competenciesarenotenabled', 'core_competency');
}
$frameworks = framework_additions::frameworks();

// Confirmed: add from the file still in the user's draft area.
if (optional_param('confirm', 0, PARAM_BOOL)) {
    require_sesskey();
    $frameworkid = required_param('framework', PARAM_INT);
    $draftid = required_param('draft', PARAM_INT);
    if (!isset($frameworks[$frameworkid])) {
        throw new required_capability_exception(
            context_system::instance(),
            'moodle/competency:competencymanage',
            'nopermissions',
            ''
        );
    }
    $files = get_file_storage()->get_area_files(
        context_user::instance($USER->id)->id,
        'user',
        'draft',
        $draftid,
        'id DESC',
        false
    );
    $file = reset($files);
    if (!$file) {
        redirect($url, $str('fwadd_expired'), null, \core\output\notification::NOTIFY_ERROR);
    }
    $added = framework_additions::apply($file->get_content(), $frameworkid);
    redirect(
        new moodle_url('/admin/tool/lp/competencies.php', ['competencyframeworkid' => $frameworkid,
            'pagecontextid' => context_system::instance()->id]),
        $str('fwadd_done', $added),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$form = new framework_add_form($url, ['frameworks' => $frameworks]);
echo $OUTPUT->header();

if (!$frameworks) {
    echo $OUTPUT->notification($str('fwadd_noframeworks'), 'info');
    echo $OUTPUT->footer();
    exit;
}

if ($data = $form->get_data()) {
    $content = (string) $form->get_file_content('csvfile');
    $preview = framework_additions::preview($content, (int) $data->framework);
    echo $OUTPUT->heading($str('fwadd_previewheading', $frameworks[$data->framework]), 3);
    foreach ($preview->errors as $error) {
        echo $OUTPUT->notification(s($error), 'error');
    }
    if (!$preview->errors) {
        $c = $preview->counts;
        echo html_writer::tag('p', s($str('fwadd_summary', (object) ['add' => $c['add'], 'same' => $c['same'],
            'different' => $c['different'], 'error' => $c['error']])));
        $labels = [
            framework_additions::ADD => $str('fwadd_status_add'),
            framework_additions::DIFFERENT => $str('fwadd_status_different'),
            framework_additions::ERROR => $str('fwadd_status_error'),
        ];
        $classes = [framework_additions::ADD => 'badge bg-success text-white',
            framework_additions::DIFFERENT => 'badge bg-warning text-dark',
            framework_additions::ERROR => 'badge bg-danger text-white'];
        $shown = array_filter($preview->rows, fn($row) => $row->status !== framework_additions::SAME);
        if ($shown) {
            $table = new html_table();
            $table->head = [$str('fwadd_line'), get_string('idnumber'), get_string('shortname'),
                $str('fwadd_parent'), get_string('status'), $str('fwadd_note')];
            $table->attributes['class'] = 'generaltable table-sm';
            foreach ($shown as $row) {
                $table->data[] = [$row->line, s($row->idnumber), s($row->shortname),
                    s($row->parent !== '' ? $row->parent : $str('fwadd_toplevel')),
                    html_writer::span(s($labels[$row->status]), $classes[$row->status]), s($row->note)];
            }
            echo sticky_table::render($table);
        }
        if ($c['add']) {
            echo html_writer::tag('p', s($str('fwadd_confirmnote')));
            echo $OUTPUT->render(new single_button(
                new moodle_url($url, ['confirm' => 1,
                'framework' => (int) $data->framework, 'draft' => (int) $data->csvfile, 'sesskey' => sesskey()]),
                $str('fwadd_confirm', $c['add']),
                'post',
                single_button::BUTTON_PRIMARY
            ));
        } else {
            echo $OUTPUT->notification($str('fwadd_nothing'), 'info');
        }
    }
    echo $OUTPUT->single_button($url, $str('fwadd_startover'), 'get');
} else {
    $form->display();
}
echo $OUTPUT->footer();
