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
 * Validation log: record a validation made from a validation sample (validators, their judgement of each sampled
 * judgement, findings and actions), or a pre-use review of an assessment tool (validators, their answer to each check
 * beside the tool's facts, findings and actions), then finalise it so it's locked and fingerprinted.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use report_evidencereporter\local\dates;
use report_evidencereporter\local\findings_import;
use report_evidencereporter\local\sampling;
use report_evidencereporter\local\scope;
use report_evidencereporter\local\terms;
use report_evidencereporter\local\tool_details;
use report_evidencereporter\local\tool_review;
use report_evidencereporter\local\validation;

$id = optional_param('id', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

admin_externalpage_setup('report_evidencereporter_validation');
$context = context_system::instance();
require_capability(validation::CAPABILITY, $context);
$listurl = new moodle_url('/report/evidencereporter/validation.php');

if (!\core_competency\api::is_enabled()) {
    throw new moodle_exception('competenciesarenotenabled', 'core_competency');
}
$str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
$userlink = function (int $userid): string {
    $user = $userid ? core_user::get_user($userid) : null;
    return $user ? fullname($user) : '-';
};
// A tool's name with its course, linked.
$toollink = function (?cm_info $cm): string {
    if (!$cm) {
        return get_string('preusetoolgone', 'report_evidencereporter');
    }
    return html_writer::link($cm->url ?? new moodle_url('/course/view.php', ['id' => $cm->course]), $cm->get_formatted_name())
        . ' — ' . format_string($cm->get_course()->shortname);
};
// The facts shown beside a check.
$factshtml = function (array $facts, string $check): string {
    $rows = '';
    foreach (tool_review::CHECKS[$check] as $key) {
        if (empty($facts[$key])) {
            continue;
        }
        $f = $facts[$key];
        $flag = $f['ok'] === null ? '' : ($f['ok']
            ? html_writer::span(get_string('preusefactok', 'report_evidencereporter'), 'badge bg-success ms-1')
            : html_writer::span(get_string('preusefactcheck', 'report_evidencereporter'), 'badge bg-warning text-dark ms-1'));
        $value = nl2br(s($f['value'])) . $flag;
        if (!empty($f['items'])) {
            $value .= html_writer::alist(array_map('s', $f['items']), ['class' => 'small mb-0']);
        }
        $rows .= html_writer::tag('dt', s($f['label']), ['class' => 'col-sm-4 fw-normal text-muted'])
            . html_writer::tag('dd', $value, ['class' => 'col-sm-8']);
    }
    return $rows ? html_writer::tag('dl', $rows, ['class' => 'row small er-toolfacts mb-2']) : '';
};

// The list of validations, and a form to start one.
if (!$id) {
    $samples = [];
    foreach (sampling::get_samples() as $sample) {
        $samples[$sample->id] = format_string($sample->name) . ' (' . dates::date((int) $sample->timecreated) . ')';
    }
    $form = $samples ? new \report_evidencereporter\form\validation_create_form($listurl, ['samples' => $samples]) : null;

    // Pre-use review: choose the course, then the tool.
    $precourseid = optional_param('courseid', 0, PARAM_INT);
    $precustom = [];
    if ($precourseid) {
        $precourse = get_course($precourseid);
        $tools = [];
        foreach (tool_review::get_tools($precourseid) as $cmid => $cm) {
            $version = tool_details::get($cmid)->toolversion;
            $tools[$cmid] = $cm->get_formatted_name() . (trim($version) !== '' ? ' (' . $version . ')' : '');
        }
        $precustom = ['courseid' => $precourseid, 'coursename' => format_string($precourse->fullname), 'tools' => $tools];
    }
    $preform = new \report_evidencereporter\form\validation_preuse_form($listurl, $precustom);
    if ($action === 'createpre' && ($data = $preform->get_data())) {
        if (empty($data->cmid)) {
            redirect(new moodle_url($listurl, ['courseid' => (int) $data->courseid]) . '#preuse');
        }
        $cm = get_fast_modinfo((int) $data->courseid)->get_cm((int) $data->cmid);
        $name = trim((string) $data->name);
        if ($name === '') {
            $version = trim(tool_details::get((int) $cm->id)->toolversion);
            $name = $str('preusedefaultname', $cm->get_formatted_name() . ($version !== '' ? ' ' . $version : ''));
        }
        $newid = validation::create_preuse($name, (int) $cm->id);
        redirect(
            new moodle_url($listurl, ['id' => $newid]),
            $str('validationstarted'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    if ($action !== 'createpre' && $form && ($data = $form->get_data())) {
        $newid = validation::create(trim($data->name), (int) $data->sampleid);
        redirect(
            new moodle_url($listurl, ['id' => $newid]),
            $str('validationstarted'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('validationlog'));
    echo html_writer::tag('p', $str('validationintro') . ' ' . html_writer::link(
        new moodle_url('/report/evidencereporter/schedule.php'),
        $str('schedulelink')
    ) . (has_capability(\report_evidencereporter\local\improvements::CAPABILITY, $context) ? ' ' . html_writer::link(
        new moodle_url('/report/evidencereporter/improvements.php'),
        $str('cilink')
    ) : ''));
    $validations = validation::get_all();
    if ($validations) {
        $table = new html_table();
        $table->head = [$str('validationname'), $str('validationtype'), $str('validationsampleortool'),
            $str('validationstatus'), $str('validationstartedon'), $str('validationfinalisedon')];
        foreach ($validations as $v) {
            $what = validation::is_preuse($v)
                ? $toollink(validation::get_tool($v)) . (validation::is_stale($v)
                    ? ' ' . html_writer::span($str('preusestale'), 'badge bg-warning text-dark') : '')
                : format_string((string) $v->samplename);
            $table->data[] = [
                html_writer::link(new moodle_url($listurl, ['id' => $v->id]), format_string($v->name)),
                $str('validationtype_' . $v->type),
                $what,
                validation::is_final($v)
                    ? html_writer::span($str('validationstatus_final'), 'badge bg-success')
                    : html_writer::span($str('validationstatus_draft'), 'badge bg-secondary'),
                dates::date((int) $v->timecreated),
                $v->timefinalised ? dates::date((int) $v->timefinalised) : '-',
            ];
        }
        echo html_writer::table($table);
    }
    echo $OUTPUT->heading($str('validationnew'), 3);
    if ($form) {
        $form->display();
    } else {
        echo $OUTPUT->notification(
            $str('validationnosamples', (new moodle_url('/report/evidencereporter/sampling.php'))->out()),
            \core\output\notification::NOTIFY_INFO
        );
    }
    echo html_writer::tag('a', '', ['id' => 'preuse']);
    echo $OUTPUT->heading($str('preusenew'), 3);
    echo html_writer::tag('p', $str('preuseintro'));
    if ($precourseid && empty($precustom['tools'])) {
        echo $OUTPUT->notification($str('preusenotools'), \core\output\notification::NOTIFY_INFO);
    }
    $preform->display();
    echo $OUTPUT->footer();
    die;
}

// One validation.
$validation = validation::get($id);
$url = new moodle_url($listurl, ['id' => $id]);
$PAGE->set_url($url);
$PAGE->navbar->add(format_string($validation->name), $url);
$final = validation::is_final($validation);

// The sample register to fill in (the same file as in the sample download), logged in the export register.
if ($action === 'register' && !validation::is_preuse($validation)) {
    $sample = $DB->get_record(sampling::TABLE, ['id' => $validation->sampleid], '*', MUST_EXIST);
    $hide = optional_param('redact', 0, PARAM_BOOL);
    $redact = ['redactname' => (int) $hide, 'redactusername' => (int) $hide];
    $csv = sampling::register_csv((int) $sample->id, $redact);
    $filename = clean_filename($str('sampleregister') . ' - ' . format_string($sample->name) . '.csv');
    $path = make_request_directory() . '/register.csv';
    file_put_contents($path, $csv);
    \report_evidencereporter\local\exports::log(
        \report_evidencereporter\local\exports::TYPE_SAMPLE,
        $path,
        $filename,
        $redact + ['sampleid' => (int) $sample->id, 'learners' => count(sampling::get_items((int) $sample->id)),
        'description' => $str(
            'sampleregisterdownload',
            format_string($sample->name)
        )]
    );
    send_file($csv, $filename, 0, 0, true, true, 'text/csv');
}

// The report, as a PDF.
if ($action === 'report') {
    $report = new \report_evidencereporter\local\validation_report($validation, optional_param('redact', 0, PARAM_BOOL));
    send_file($report->build_pdf(), $report->get_filename(), 0, 0, true, true, 'application/pdf');
}

// Simple actions (with sesskey).
if (
    in_array($action, ['removevalidator', 'removefinding', 'finalise', 'delete', 'closeaction', 'confirmimport',
        'cancelimport'], true)
) {
    require_sesskey();
    if ($action === 'confirmimport') {
        $count = findings_import::import_pending($validation);
        redirect($url, $str('importfindingsdone', $count), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    if ($action === 'cancelimport') {
        findings_import::clear_pending($id);
        redirect($url);
    }
    if ($action === 'removevalidator') {
        validation::remove_validator($id, required_param('validatorid', PARAM_INT));
        redirect($url);
    }
    if ($action === 'removefinding') {
        validation::remove_finding($id, required_param('findingid', PARAM_INT));
        redirect($url);
    }
    if ($action === 'closeaction') {
        $findingid = required_param('findingid', PARAM_INT);
        $DB->get_record(validation::FINDINGS, ['id' => $findingid, 'validationid' => $id], 'id', MUST_EXIST);
        validation::close_action($findingid, optional_param('closednote', '', PARAM_TEXT));
        redirect($url, $str('validationactionclosed'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    if ($action === 'finalise' && optional_param('confirm', 0, PARAM_BOOL)) {
        $missing = validation::finalise($id);
        redirect(
            $url,
            $missing ? implode(' ', $missing) : $str('validationfinalised'),
            null,
            $missing ? \core\output\notification::NOTIFY_ERROR : \core\output\notification::NOTIFY_SUCCESS
        );
    }
    if ($action === 'delete' && optional_param('confirm', 0, PARAM_BOOL)) {
        validation::delete($id);
        redirect($listurl, $str('validationdeleted'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

// The sample's judgements, with labels for the form.
$items = validation::get_items($validation);
$judgements = validation::get_judgements($id);
$units = [];
$labels = [];
foreach ($items as $n => $item) {
    $learner = core_user::get_user($item->userid);
    $units[$item->competencyid] ??= $DB->get_record('competency', ['id' => $item->competencyid], 'id, shortname, idnumber');
    $unit = $units[$item->competencyid] ? scope::unit_label($units[$item->competencyid]) : '';
    $summary = new moodle_url('/report/evidencereporter/print.php', ['userid' => $item->userid,
        'scope' => scope::UNIT, 'competencyid' => $item->competencyid, 'courseid' => $item->courseid]);
    $details = implode(' · ', array_filter([
        terms::get('assessor') . ': ' . $userlink((int) $item->assessorid),
        $str('sampleresult') . ': ' . s($item->result),
        $item->judged ? $str('samplejudged') . ': ' . dates::date((int) $item->judged) : '',
        html_writer::link($summary, $str('validationopenevidence'), ['target' => '_blank']),
    ]));
    $labels[(int) $item->id] = [
        'title' => '#' . ($n + 1) . ' ' . ($learner ? fullname($learner) : '') . ' — ' . $unit . ' — '
            . format_string((string) $DB->get_field('course', 'shortname', ['id' => $item->courseid])),
        'details' => $details,
    ];
}

// A pre-use review's tool and its facts (as kept at sign-off, or as they are now).
$preuse = validation::is_preuse($validation);
$tool = $preuse ? validation::get_tool($validation) : null;
$facts = $preuse ? validation::get_facts($validation) : [];
$checks = $preuse ? validation::get_checks($id) : [];

// Forms (draft only).
$validatorform = $judgeform = $findingform = $checksform = $confirmform = $importform = null;
if (!$final) {
    $validatorform = new \report_evidencereporter\form\validation_validator_form($url);
    $validatorform->set_data(['id' => $id]);
    if ($action === 'addvalidator' && ($data = $validatorform->get_data())) {
        validation::add_validator($id, $data);
        redirect($url, $str('validatoradded'), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    // Record a validator's confirmation for them.
    $confirmform = null;
    if ($action === 'recordconfirm') {
        $validatorid = required_param('validatorid', PARAM_INT);
        $validator = $DB->get_record(validation::VALIDATORS, ['id' => $validatorid, 'validationid' => $id], '*', MUST_EXIST);
        $confirmform = new \report_evidencereporter\form\validation_confirm_form($url, ['name' => $validator->name]);
        $draftitemid = file_get_submitted_draft_itemid('files');
        file_prepare_draft_area(
            $draftitemid,
            $context->id,
            'report_evidencereporter',
            validation::CONFIRM_FILEAREA,
            $validatorid,
            ['subdirs' => 0, 'maxfiles' => 5]
        );
        $confirmform->set_data(['id' => $id, 'validatorid' => $validatorid, 'files' => $draftitemid,
            'note' => $validator->confirmnote]);
        if ($confirmform->is_cancelled()) {
            redirect($url);
        }
        if ($data = $confirmform->get_data()) {
            validation::confirm($validatorid, (string) $data->note, (int) $data->files);
            redirect(
                $url,
                $str('validatorconfirmrecorded', $validator->name),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
    }

    if ($preuse) {
        $checkhtml = [];
        foreach (array_keys(tool_review::CHECKS) as $check) {
            $checkhtml[$check] = $factshtml($facts, $check);
        }
        $checksform = new \report_evidencereporter\form\validation_checks_form($url, ['checks' => $checkhtml]);
        $defaults = ['id' => $id, 'summary' => $validation->summary, 'response' => [], 'notes' => []];
        foreach ($checks as $check => $c) {
            $defaults['response'][$check] = $c->response;
            $defaults['notes'][$check] = $c->notes;
        }
        $checksform->set_data($defaults);
        if ($action === 'checks' && ($data = $checksform->get_data())) {
            foreach (array_keys(tool_review::CHECKS) as $check) {
                validation::set_check(
                    $id,
                    $check,
                    (string) ($data->response[$check] ?? ''),
                    trim((string) ($data->notes[$check] ?? ''))
                );
            }
            validation::set_summary($id, trim((string) $data->summary));
            redirect($url, $str('validationsaved'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
    }
    $judgeform = new \report_evidencereporter\form\validation_judgements_form($url, ['items' => $labels]);
    $defaults = ['id' => $id, 'summary' => $validation->summary, 'judgement' => [], 'notes' => []];
    foreach ($judgements as $itemid => $j) {
        $defaults['judgement'][$itemid] = $j->judgement;
        $defaults['notes'][$itemid] = $j->notes;
    }
    $judgeform->set_data($defaults);
    if ($action === 'judge' && ($data = $judgeform->get_data())) {
        foreach (array_keys($labels) as $itemid) {
            validation::set_judgement(
                $id,
                $itemid,
                (string) ($data->judgement[$itemid] ?? ''),
                trim((string) ($data->notes[$itemid] ?? ''))
            );
        }
        validation::set_summary($id, trim((string) $data->summary));
        redirect($url, $str('validationsaved'), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    // Import a validator's findings from the sample register they filled in.
    if (!$preuse) {
        $importform = new \report_evidencereporter\form\findings_import_form($url);
        $importform->set_data(['id' => $id]);
        if ($action === 'importfindings' && ($data = $importform->get_data())) {
            findings_import::set_pending($id, (int) $data->register);
            redirect(new moodle_url($url, ['action' => 'previewimport']));
        }
    }

    $findingform = new \report_evidencereporter\form\validation_finding_form($url);
    $findingform->set_data(['id' => $id]);
    if ($action === 'addfinding' && ($data = $findingform->get_data())) {
        validation::add_finding($id, (object) [
            'type' => $data->type,
            'finding' => $data->finding,
            'action' => $data->type === 'improvement' ? $data->actiontext : '',
            'ownerid' => $data->type === 'improvement' ? (int) $data->ownerid : 0,
            'duedate' => $data->type === 'improvement' ? (int) $data->duedate : 0,
        ]);
        redirect($url, $str('validationfindingadded'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($validation->name));

// Confirmations.
if ($action === 'finalise' && !$final && !optional_param('confirm', 0, PARAM_BOOL)) {
    echo $OUTPUT->confirm(
        $str('validationfinaliseconfirm'),
        new moodle_url($url, ['action' => 'finalise', 'confirm' => 1, 'sesskey' => sesskey()]),
        $url
    );
    echo $OUTPUT->footer();
    die;
}
if ($action === 'delete' && !$final && !optional_param('confirm', 0, PARAM_BOOL)) {
    echo $OUTPUT->confirm(
        $str('validationdeleteconfirm'),
        new moodle_url($url, ['action' => 'delete', 'confirm' => 1, 'sesskey' => sesskey()]),
        $url
    );
    echo $OUTPUT->footer();
    die;
}

// The record.
$sample = $DB->get_record(sampling::TABLE, ['id' => $validation->sampleid]);
$record = [
    $str('validationtype') => $str('validationtype_' . $validation->type),
    $str('validationstatus') => $final ? $str('validationstatus_final') : $str('validationstatus_draft'),
];
if ($preuse) {
    $record[$str('preusetool')] = $tool ? $tool->get_formatted_name() . ' — ' . format_string($tool->get_course()->shortname)
        : $str('preusetoolgone');
    $record[$str('preuseversion')] = trim((string) $validation->toolversion) !== '' ? $validation->toolversion
        : $str('toolfactnotset');
} else {
    $record[$str('validationsample')] = $sample ? format_string($sample->name) . ' — ' . $str(
        'sampledrawcode',
        ['code' => $sample->seed, 'check' => substr($sample->populationhash, 0, 8)]
    ) : '-';
}
$record += [
    $str('validationstartedby') => $userlink((int) $validation->createdby) . ', ' . dates::datetime((int) $validation->timecreated),
];
if ($final) {
    $record[$str('validationfinalisedby')] = $userlink((int) $validation->finalisedby) . ', '
        . dates::datetime((int) $validation->timefinalised);
    $verified = validation::verify($validation);
    $record[$str('validationfingerprint')] = substr($validation->contenthash, 0, 16) . ' — '
        . ($verified ? $str('validationfingerprintok') : $str('validationfingerprintchanged'));
}
$dl = '';
foreach ($record as $label => $value) {
    $dl .= html_writer::tag('dt', s($label), ['class' => 'col-sm-3']) . html_writer::tag('dd', s($value), ['class' => 'col-sm-9']);
}
echo html_writer::tag('dl', $dl, ['class' => 'row']);
if ($tool) {
    $toolurl = $tool->url ?? new moodle_url('/course/view.php', ['id' => $tool->course]);
    $editurl = new moodle_url('/course/modedit.php', ['update' => $tool->id]);
    echo html_writer::div(html_writer::link($toolurl, $str('preuseopentool')) . ' · '
        . html_writer::link($editurl, $str('preuseedittool')));
}
if ($changedparts = validation::changed_parts($validation)) {
    echo $OUTPUT->notification($str('preusechangedwarning', \report_evidencereporter\local\tool_fingerprint::describe(
        $changedparts
    )), \core\output\notification::NOTIFY_WARNING);
}
if (validation::is_stale($validation)) {
    echo $OUTPUT->notification($str('preusestalewarning', [
        'reviewed' => (string) $validation->toolversion,
        'now' => (string) tool_details::get((int) $validation->cmid)->toolversion,
    ]), \core\output\notification::NOTIFY_WARNING);
}
if ($sample) {
    echo html_writer::link(
        new moodle_url('/report/evidencereporter/sampling.php', ['id' => $sample->id]),
        $str('validationviewsample')
    );
}

echo html_writer::div(
    html_writer::link(
        new moodle_url($url, ['action' => 'report']),
        $str('vreportdownload'),
        ['class' => 'btn btn-secondary btn-sm me-2']
    )
        . ($preuse ? '' : html_writer::link(
            new moodle_url($url, ['action' => 'report', 'redact' => 1]),
            $str('vreportdownloadredacted'),
            ['class' => 'btn btn-outline-secondary btn-sm']
        )),
    'my-2'
);

// Independence and what's missing.
if ($warnings = validation::independence_warnings($validation)) {
    echo $OUTPUT->notification(html_writer::alist(array_map('s', $warnings)), \core\output\notification::NOTIFY_WARNING);
}

// Validators.
echo $OUTPUT->heading($str('validators'), 3);
$validators = validation::get_validators($id);
if ($validators) {
    $table = new html_table();
    $table->head = [$str('validatorname'), $str('validatororganisation'), $str('validatorcredentials'),
        $str('validatorroles'), $str('validatordeclaration'), $str('validatorconfirmation'), ''];
    $reviewed = validation::reviewed_hash($validation);
    foreach ($validators as $v) {
        // Confirmation: when, or who recorded it and how, with any files; a draft offers to confirm.
        $confirm = s(validation::confirmation_text($v, $reviewed));
        foreach (validation::confirmation_files((int) $v->id) as $file) {
            $confirm .= html_writer::div(html_writer::link(moodle_url::make_pluginfile_url(
                $file->get_contextid(),
                $file->get_component(),
                $file->get_filearea(),
                $file->get_itemid(),
                $file->get_filepath(),
                $file->get_filename(),
                true
            ), s($file->get_filename())), 'small');
        }
        if (!$final && validation::confirmation_state($v, $reviewed) !== validation::CONFIRM_DONE) {
            $confirm .= html_writer::div(validation::is_self($v)
                ? html_writer::link(
                    new moodle_url('/report/evidencereporter/myvalidations.php', ['id' => $id]),
                    $str('validatorconfirmnow')
                )
                : html_writer::link(
                    new moodle_url($url, ['action' => 'recordconfirm', 'validatorid' => $v->id]),
                    $str('validatorconfirmrecord')
                ), 'small');
        }
        $roles = array_filter([
            $v->designed ? $str('validatordesignedshort') : '',
            $v->delivered ? $str('validatordeliveredshort') : '',
            $v->independent ? $str('validatorindependentshort') : '',
        ]);
        $table->data[] = [
            s($v->name) . ($v->userid ? '' : ' ' . html_writer::span($str('validatorexternalshort'), 'badge bg-info')),
            s($v->organisation),
            s($v->credentials),
            implode(', ', $roles),
            $v->declared ? $str('validatordeclaredon', dates::date((int) $v->timedeclared)) : $str('validatornotdeclared'),
            $confirm,
            $final ? '' : html_writer::link(new moodle_url($url, ['action' => 'removevalidator', 'validatorid' => $v->id,
                'sesskey' => sesskey()]), get_string('remove')),
        ];
    }
    echo html_writer::table($table);
}
if (!empty($confirmform)) {
    echo $OUTPUT->heading($str('validatorconfirmrecord'), 4);
    $confirmform->display();
} else if ($validatorform) {
    $validatorform->display();
}

// A pre-use review's checks; otherwise the sampled judgements.
if ($preuse) {
    echo $OUTPUT->heading($str('preusechecks'), 3);
    echo html_writer::tag('p', $final ? $str('preusechecksfinal') : $str('preusechecksintro'));
    if ($checksform) {
        $checksform->display();
    } else {
        foreach (array_keys(tool_review::CHECKS) as $check) {
            $c = $checks[$check] ?? null;
            echo html_writer::start_div('card mb-2');
            echo html_writer::start_div('card-body');
            echo $OUTPUT->heading($str('preusecheck_' . $check), 4, 'h5');
            echo html_writer::tag('p', $str('preusecheck_' . $check . '_desc'), ['class' => 'small']);
            echo $factshtml($facts, $check);
            echo html_writer::tag('p', html_writer::tag('strong', $str('preuseresponse')) . ': '
                . ($c && $c->response !== '' ? $str('preuseresponse_' . $c->response) : '-')
                . ($c && trim((string) $c->notes) !== '' ? ' — ' . s($c->notes) : ''));
            echo html_writer::end_div();
            echo html_writer::end_div();
        }
        if (trim((string) $validation->summary) !== '') {
            echo $OUTPUT->heading($str('validationsummary'), 4);
            echo html_writer::tag('p', nl2br(s($validation->summary)));
        }
    }
}
if (!$preuse) {
    echo $OUTPUT->heading($str('validationjudgements'), 3);
    // A validator's findings: preview an upload, or offer to import one; the registers already imported.
    $pending = $final ? null : findings_import::pending_file($id);
    if ($action === 'previewimport' && $pending) {
        $preview = findings_import::preview($pending->get_content(), $validation);
        echo $OUTPUT->heading($str('importfindingspreviewof', s($pending->get_filename())), 4);
        if ($preview->error !== '') {
            echo $OUTPUT->notification($preview->error, \core\output\notification::NOTIFY_ERROR);
        } else {
            $table = new html_table();
            $table->head = [$str('importfindingsnumber'), terms::get('unit'), $str('importfindingscurrent'),
                $str('importfindingsnew'), $str('validationnotes'), $str('importfindingsstatus')];
            $counts = [];
            foreach ($preview->rows as $row) {
                $counts[$row->status] = ($counts[$row->status] ?? 0) + 1;
                $decision = fn($j) => $j === '' ? '-' : $str('validationjudgement_' . $j);
                $badge = ['new' => 'bg-success', 'changed' => 'bg-warning text-dark', 'same' => 'bg-secondary',
                    'skip' => 'bg-light text-dark', 'error' => 'bg-danger'][$row->status];
                $table->data[] = [s($row->number), s($row->unit), $decision($row->current),
                    $row->status === findings_import::ERROR || $row->status === findings_import::SKIP ? '-'
                        : $decision($row->judgement), s($row->comment),
                    html_writer::span($str('importfindingsstatus_' . $row->status), 'badge ' . $badge)
                        . ($row->message !== '' ? html_writer::div(s($row->message), 'small') : '')];
            }
            echo html_writer::table($table);
            $saving = ($counts['new'] ?? 0) + ($counts['changed'] ?? 0);
            echo html_writer::tag('p', $str('importfindingssummary', (object) ['saving' => $saving,
                'errors' => $counts['error'] ?? 0]));
            if ($saving) {
                echo $OUTPUT->render(new single_button(new moodle_url($url, ['action' => 'confirmimport',
                    'sesskey' => sesskey()]), $str('importfindingsimport', $saving), 'post', single_button::BUTTON_PRIMARY));
            }
        }
        echo $OUTPUT->single_button(
            new moodle_url($url, ['action' => 'cancelimport', 'sesskey' => sesskey()]),
            get_string('cancel'),
            'post'
        );
    } else if ($importform) {
        echo html_writer::start_tag('details', ['class' => 'mb-3']);
        echo html_writer::tag('summary', $str('importfindings'));
        echo html_writer::tag('p', $str('sampleregisterget') . ' '
            . html_writer::link(new moodle_url($url, ['action' => 'register']), $str('sampleregisterdownloadlink')) . ' · '
            . html_writer::link(
                new moodle_url($url, ['action' => 'register', 'redact' => 1]),
                $str('sampleregisterdownloadredacted')
            ));
        $importform->display();
        echo html_writer::end_tag('details');
    }
    if ($imported = findings_import::imported_files($id)) {
        $links = array_map(fn($file) => html_writer::link(moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename(),
            true
        ), s($file->get_filename())), $imported);
        echo html_writer::div($str('importfindingsfiles') . ' ' . implode(', ', $links), 'small mb-3');
    }
}
if (!$preuse && $judgeform) {
    $judgeform->display();
} else if (!$preuse) {
    $table = new html_table();
    $table->head = ['#', $str('validationsampledjudgement'), $str('validationjudgement'), $str('validationnotes')];
    $n = 0;
    foreach ($labels as $itemid => $label) {
        $j = $judgements[$itemid] ?? null;
        $table->data[] = [++$n, s($label['title']) . html_writer::div($label['details'], 'small'),
            $j && $j->judgement !== '' ? $str('validationjudgement_' . $j->judgement) : '-', $j ? s($j->notes) : ''];
    }
    echo html_writer::table($table);
    if (trim((string) $validation->summary) !== '') {
        echo $OUTPUT->heading($str('validationsummary'), 4);
        echo html_writer::tag('p', nl2br(s($validation->summary)));
    }
}

// Findings and actions.
echo $OUTPUT->heading($str('validationfindings'), 3);
$findings = validation::get_findings($id);
if ($findings) {
    $table = new html_table();
    $table->head = [$str('validationfindingtype'), $str('validationfinding'), $str('validationaction'),
        $str('validationactionowner'), $str('validationactiondue'), $str('validationactionstatus'), ''];
    foreach ($findings as $f) {
        $status = '';
        $links = '';
        if ($f->type === 'improvement') {
            $status = $f->status === 'closed'
                ? html_writer::span($str('validationactionstatus_closed'), 'badge bg-success') . html_writer::div(
                    s($f->closednote) . ' — ' . $userlink((int) $f->closedby) . ', ' . dates::date((int) $f->timeclosed),
                    'small text-muted'
                )
                : html_writer::span($str('validationactionstatus_open'), 'badge bg-warning text-dark');
            if ($f->status !== 'closed') {
                $links .= html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false),
                    'class' => 'd-flex gap-1']) .
                    html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
                    html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'closeaction']) .
                    html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'findingid', 'value' => $f->id]) .
                    html_writer::empty_tag('input', ['type' => 'text', 'name' => 'closednote',
                        'class' => 'form-control form-control-sm', 'placeholder' => $str('validationactiondone'),
                        'aria-label' => $str('validationactiondone')]) .
                    html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-success',
                        'value' => $str('validationactionclose')]) .
                    html_writer::end_tag('form');
            }
        }
        if (!$final) {
            $links .= html_writer::link(new moodle_url($url, ['action' => 'removefinding', 'findingid' => $f->id,
                'sesskey' => sesskey()]), get_string('remove'));
        }
        $table->data[] = [
            $str('validationfinding_' . $f->type),
            nl2br(s($f->finding)),
            nl2br(s($f->action)),
            $f->ownerid ? $userlink((int) $f->ownerid) : '',
            $f->duedate ? dates::date((int) $f->duedate) : '',
            $status,
            $links,
        ];
    }
    echo html_writer::table($table);
}
if ($findingform) {
    $findingform->display();
}

// Finalise.
if (!$final) {
    echo $OUTPUT->heading($str('validationfinalise'), 3);
    $missing = validation::missing($validation);
    if ($missing) {
        echo $OUTPUT->notification(
            $str('validationstillneeded') . html_writer::alist(array_map('s', $missing)),
            \core\output\notification::NOTIFY_INFO
        );
    } else {
        echo html_writer::tag('p', $str('validationfinaliseintro'));
        echo $OUTPUT->single_button(
            new moodle_url($url, ['action' => 'finalise', 'sesskey' => sesskey()]),
            $str('validationfinalise'),
            'get',
            ['type' => \single_button::BUTTON_PRIMARY]
        );
    }
    echo html_writer::div($OUTPUT->single_button(
        new moodle_url($url, ['action' => 'delete', 'sesskey' => sesskey()]),
        $str('validationdelete'),
        'get'
    ), 'mt-3');
}
echo html_writer::div(html_writer::link($listurl, $str('validationbacktolist')), 'mt-3');
echo $OUTPUT->footer();
