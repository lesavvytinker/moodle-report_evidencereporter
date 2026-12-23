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

use report_evidencereporter\local\dates;
use report_evidencereporter\local\notifications;
use report_evidencereporter\local\terms;
use report_evidencereporter\local\tool_review;
use report_evidencereporter\local\validation;
use report_evidencereporter\local\validation_documents;
use report_evidencereporter\output\sticky_table;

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
$str = fn($key, $a = null) => terms::str($key, $a);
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
    $table->head = [$str('validationname'), $str('validationtype'), $str('validationstatus'),
        $str('validatordeclaration'), $str('validatorconfirmation')];
    foreach ($mine as $v) {
        $validator = $DB->get_record(validation::VALIDATORS, ['id' => $v->validatorid], '*', MUST_EXIST);
        $table->data[] = [
            html_writer::link(new moodle_url($listurl, ['id' => $v->id]), format_string($v->name)),
            $str('validationtype_' . $v->type),
            validation::is_final($v) ? $str('validationstatus_final') : $str('validationstatus_draft'),
            $validator->declared ? $str('validatordeclaredon', dates::date((int) $validator->timedeclared))
                : $str('validatornotdeclared'),
            s(validation::confirmation_text($validator, validation::reviewed_hash($v))),
        ];
    }
    echo sticky_table::render($table);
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
    if (!$validator->declared) {
        redirect($url, $str('validatordeclarefirst'), null, \core\output\notification::NOTIFY_ERROR);
    }
    if ($unanswered = validation::unanswered($validation)) {
        redirect(
            $url,
            get_string('validatorconfirmunanswered', 'report_evidencereporter', implode(' ', $unanswered)),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    validation::confirm((int) $validator->id);
    redirect($url, $str('validatorconfirmdone'), null, \core\output\notification::NOTIFY_SUCCESS);
}

// A draft: the validator adds supporting documents, answers the checks (a pre-use review) or judges each sampled
// judgement, and suggests findings.
$declareform = $answerform = $suggestform = $documentsform = null;
if (!$final) {
    // Their own independence declaration, starting from the involvement entered when they were added.
    $declareform = new \report_evidencereporter\form\validation_declaration_form($url);
    $declareform->set_data(['id' => $id, 'designed' => $validator->designed, 'delivered' => $validator->delivered,
        'independent' => $validator->independent, 'declared' => $validator->declared]);
    if ($action === 'declare' && ($data = $declareform->get_data())) {
        validation::declare_independence((int) $validator->id, $data);
        redirect($url, $str('validatordeclaredone'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    $documentsform = new \report_evidencereporter\form\validation_documents_form($url, ['add' => true]);
    $documentsform->set_data(['id' => $id]);
    if ($action === 'adddocuments' && ($data = $documentsform->get_data())) {
        $added = validation_documents::add_from_draft($id, (int) $data->documents);
        redirect($url, $str('vdocsadded_n', $added), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}
if (validation::can_answer($validation, (int) $USER->id)) {
    if (validation::is_preuse($validation)) {
        $facts = validation::get_facts($validation);
        $checks = validation::get_checks($id);
        $checkhtml = [];
        foreach (array_keys(tool_review::CHECKS) as $check) {
            $c = $checks[$check] ?? null;
            $by = $c && (int) $c->userid ? core_user::get_user((int) $c->userid) : null;
            $checkhtml[$check] = tool_review::facts_html($facts, $check) . ($by
                ? html_writer::div($str('preuseansweredby', ['name' => fullname($by),
                    'when' => dates::datetime((int) $c->timemodified)]), 'small text-muted mb-2')
                : '');
        }
        $answerform = new \report_evidencereporter\form\validation_checks_form($url, ['checks' => $checkhtml,
            'nosummary' => true, 'action' => 'answer']);
        $defaults = ['id' => $id, 'response' => [], 'notes' => []];
        foreach ($checks as $check => $c) {
            $defaults['response'][$check] = $c->response;
            $defaults['notes'][$check] = $c->notes;
        }
        $answerform->set_data($defaults);
        if ($action === 'answer' && ($data = $answerform->get_data())) {
            foreach (array_keys(tool_review::CHECKS) as $check) {
                validation::set_check(
                    $id,
                    $check,
                    (string) ($data->response[$check] ?? ''),
                    trim((string) ($data->notes[$check] ?? ''))
                );
            }
            notifications::ready_to_confirm($id);
            redirect($url, $str('myvalidationanswerssaved'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
    } else {
        // The sampled judgements: theirs of each, with the evidence.
        $answerform = new \report_evidencereporter\form\validation_judgements_form($url, [
            'items' => validation::item_labels($validation), 'judgements' => validation::get_judgements($id),
            'nosummary' => true]);
        $answerform->set_data(['id' => $id]);
        if ($action === 'judge' && ($data = $answerform->get_data())) {
            $answerform->save($id, $data);
            notifications::ready_to_confirm($id);
            redirect($url, $str('myvalidationanswerssaved'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
    }
    $suggestform = new \report_evidencereporter\form\validation_finding_form($url, ['suggest' => true,
        'action' => 'suggest']);
    $suggestform->set_data(['id' => $id]);
    if ($action === 'suggest' && ($data = $suggestform->get_data())) {
        validation::add_finding($id, (object) ['type' => $data->type, 'finding' => $data->finding,
            'action' => $data->type === 'improvement' ? trim((string) ($data->actiontext ?? '')) : '']);
        redirect($url, $str('myvalidationfindingadded'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($validation->name), 3);
$reviewed = validation::reviewed_hash($validation);
$state = validation::confirmation_state($validator, $reviewed);
echo html_writer::tag('p', html_writer::tag('strong', $str('validatorconfirmation') . ': ')
    . s(validation::confirmation_text($validator, $reviewed)));

if ($declareform) {
    echo $OUTPUT->heading($str('validatordeclaration'), 4);
    echo html_writer::tag('p', $validator->declared
        ? $str('validatordeclaredon', dates::date((int) $validator->timedeclared)) . '. ' . $str('validatordeclarechange')
        : $str('validatordeclareintro'));
    $declareform->display();
}
if ($answerform) {
    echo $OUTPUT->heading($str('myvalidationanswer'), 4);
    echo html_writer::tag('p', $str(validation::is_preuse($validation)
        ? 'myvalidationanswerintro' : 'myvalidationjudgeintro'));
    $answerform->display();
    echo $OUTPUT->heading($str('myvalidationsuggest'), 4);
    echo html_writer::tag('p', $str('myvalidationsuggestintro'));
    $suggestform->display();
}
if ($documentsform) {
    echo $OUTPUT->heading($str('vdocs'), 4);
    echo html_writer::tag('p', $str('myvalidationdocsintro'));
    $documents = validation_documents::get($id);
    if ($documents) {
        echo html_writer::alist(array_map(fn($doc) => html_writer::link(validation_documents::url($doc), s($doc->get_filename()))
            . ' ' . html_writer::span('(' . s(validation_documents::added_by($doc)) . ')', 'small text-muted'), $documents));
    }
    $documentsform->display();
}
if ($final) {
    echo $OUTPUT->notification($str('myvalidationfinal'), \core\output\notification::NOTIFY_INFO);
} else if (!$validator->declared) {
    echo $OUTPUT->notification($str('validatordeclarefirst'), \core\output\notification::NOTIFY_INFO);
} else if ($unanswered = validation::unanswered($validation)) {
    echo $OUTPUT->notification(
        get_string('validatorconfirmunanswered', 'report_evidencereporter', s(implode(' ', $unanswered))),
        \core\output\notification::NOTIFY_INFO
    );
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
