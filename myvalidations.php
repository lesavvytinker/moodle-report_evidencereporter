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
 * My validations: the validations someone is a validator on, where they read the record and confirm it.
 *
 * Open to the validators named on a validation; they don't need to be able to record validations.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use report_evidencereporter\local\validation;

$id = optional_param('id', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

require_login(null, false);
if (isguestuser()) {
    throw new require_login_exception('Guests can not confirm validations');
}
if (!\core_competency\api::is_enabled()) {
    throw new moodle_exception('competenciesarenotenabled', 'core_competency');
}
$context = context_system::instance();
$str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
$listurl = new moodle_url('/report/evidencereporter/myvalidations.php');
$url = $id ? new moodle_url($listurl, ['id' => $id]) : $listurl;

$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('standard');
$PAGE->set_title($str('myvalidations'));
$PAGE->set_heading($str('myvalidations'));
$PAGE->navbar->add($str('myvalidations'), $listurl);

$mine = validation::for_validator((int) $USER->id);

// The list.
if (!$id) {
    echo $OUTPUT->header();
    echo html_writer::tag('p', $str('myvalidationsintro'));
    if (!$mine) {
        echo $OUTPUT->notification($str('myvalidationsnone'), \core\output\notification::NOTIFY_INFO);
        echo $OUTPUT->footer();
        exit;
    }
    $table = new html_table();
    $table->head = [$str('validationname'), $str('validationtype'), $str('validationstatus'), $str('validatorconfirmation')];
    foreach ($mine as $v) {
        $validator = $DB->get_record(validation::VALIDATORS, ['id' => $v->validatorid], '*', MUST_EXIST);
        $table->data[] = [
            html_writer::link(new moodle_url($listurl, ['id' => $v->id]), format_string($v->name)),
            $str('validationtype_' . $v->type),
            validation::is_final($v) ? $str('validationstatus_final') : $str('validationstatus_draft'),
            s(validation::confirmation_text($validator, validation::reviewed_hash($v))),
        ];
    }
    echo html_writer::table($table);
    echo $OUTPUT->footer();
    exit;
}

// One validation: only for its validators.
$validation = validation::get($id);
$validator = $DB->get_record(validation::VALIDATORS, ['validationid' => $id, 'userid' => $USER->id]);
if (!$validator) {
    throw new required_capability_exception($context, validation::CAPABILITY, 'nopermissions', '');
}
$PAGE->navbar->add(format_string($validation->name), $url);
$final = validation::is_final($validation);

if ($action === 'report') {
    $report = new \report_evidencereporter\local\validation_report($validation);
    send_file($report->build_pdf(), $report->get_filename(), 0, 0, true, true, 'application/pdf');
}
if ($action === 'confirm' && !$final) {
    require_sesskey();
    validation::confirm((int) $validator->id);
    redirect($url, $str('validatorconfirmdone'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($validation->name), 3);
$reviewed = validation::reviewed_hash($validation);
$state = validation::confirmation_state($validator, $reviewed);
echo html_writer::tag('p', html_writer::tag('strong', $str('validatorconfirmation') . ': ')
    . s(validation::confirmation_text($validator, $reviewed)));

if ($final) {
    echo $OUTPUT->notification($str('myvalidationfinal'), \core\output\notification::NOTIFY_INFO);
} else if ($state !== validation::CONFIRM_DONE) {
    // The statement, then the record it's about.
    $button = new single_button(
        new moodle_url($url, ['action' => 'confirm', 'sesskey' => sesskey()]),
        $str('validatorconfirmbutton'),
        'post',
        single_button::BUTTON_PRIMARY
    );
    echo $OUTPUT->box(
        html_writer::tag('p', $str('validatorconfirmstatement')) . $OUTPUT->render($button),
        'generalbox p-3 mb-3 border'
    );
}
echo html_writer::tag('p', html_writer::link(new moodle_url($url, ['action' => 'report']), $str('myvalidationpdf')));
echo $OUTPUT->box((new \report_evidencereporter\local\validation_report($validation))->build_html(), 'generalbox p-3');
echo $OUTPUT->footer();
