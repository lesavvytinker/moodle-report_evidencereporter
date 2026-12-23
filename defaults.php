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
 * RA and LLN defaults for a course or category: for everyone, and for individual learners. They answer RA and LLN in
 * every assessment below until the assessor records something different for an item.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/csvlib.class.php');

use report_evidencereporter\form\default_form;
use report_evidencereporter\form\default_import_form;
use report_evidencereporter\local\declaration_defaults;
use report_evidencereporter\local\declarations;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$contextid = required_param('contextid', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$userid = optional_param('userid', 0, PARAM_INT);

$context = context::instance_by_id($contextid);
if ($context->contextlevel == CONTEXT_COURSE) {
    $course = get_course($context->instanceid);
    require_login($course, false);
    terms::use_course((int) $course->id);
    $PAGE->set_pagelayout('report');
    $placename = format_string($course->fullname, true, ['context' => $context]);
    $PAGE->set_heading($placename);
} else if ($context->contextlevel == CONTEXT_COURSECAT) {
    require_login();
    $PAGE->set_context($context);
    $PAGE->set_pagelayout('admin');
    $category = core_course_category::get($context->instanceid, MUST_EXIST, true);
    $placename = $category->get_formatted_name();
    $PAGE->set_heading($placename);
    navigation_node::override_active_url(new moodle_url('/course/index.php', ['categoryid' => $category->id]));
} else {
    throw new moodle_exception('invalidcontext');
}
if (!declaration_defaults::can_manage($context)) {
    require_capability('report/evidencereporter:managedefaults', $context);
    throw new moodle_exception('ddefnotavailable', 'report_evidencereporter');
}

$baseurl = new moodle_url('/report/evidencereporter/defaults.php', ['contextid' => $context->id]);
$PAGE->set_url(new moodle_url($baseurl, array_filter(['action' => $action, 'userid' => $userid])));
$title = get_string('ddefs', 'report_evidencereporter');
$PAGE->set_title($title . ': ' . $placename);
$iscourse = $context->contextlevel == CONTEXT_COURSE;
$learners = declaration_defaults::get_learners($context);

// The CSV template for importing learners' defaults.
if ($action === 'template') {
    \report_evidencereporter\local\declaration_defaults_import::download_template();
    die;
}

// Remove a learner's default.
if ($action === 'delete' && $userid) {
    $record = declaration_defaults::get((int) $context->id, $userid);
    if ($record && optional_param('confirm', 0, PARAM_BOOL) && confirm_sesskey()) {
        declaration_defaults::delete((int) $record->id);
        redirect(
            $baseurl,
            get_string('ddefremoved', 'report_evidencereporter'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    if ($record) {
        $learner = core_user::get_user($userid);
        echo $OUTPUT->header();
        echo $OUTPUT->heading($title);
        echo $OUTPUT->confirm(
            get_string('ddefremoveconfirm', 'report_evidencereporter', $learner ? fullname($learner) : $userid),
            new moodle_url($baseurl, ['action' => 'delete', 'userid' => $userid, 'confirm' => 1, 'sesskey' => sesskey()]),
            $baseurl
        );
        echo $OUTPUT->footer();
        exit;
    }
    redirect($baseurl);
}

// Add or change a learner's default.
if ($action === 'edit') {
    $existing = $userid ? declaration_defaults::get((int) $context->id, $userid) : null;
    $picklist = [];
    if (!$userid) {
        $taken = declaration_defaults::get_for_context((int) $context->id);
        foreach ($learners as $id => $learner) {
            if (!isset($taken[(int) $id])) {
                $picklist[(int) $id] = fullname($learner) . ($learner->email ? ' (' . $learner->email . ')' : '');
            }
        }
    } else if (!isset($learners[$userid]) && !$existing) {
        throw new moodle_exception('invaliduser');
    }
    $form = new default_form(new moodle_url($baseurl, ['action' => 'edit', 'userid' => $userid]), [
        'contextid' => $context->id, 'userid' => $userid, 'learners' => $picklist, 'cancel' => true,
    ]);
    if ($form->is_cancelled()) {
        redirect($baseurl);
    }
    if ($data = $form->get_data()) {
        $target = (int) $data->userid;
        if (!$target || !isset($learners[$target]) && !$existing) {
            throw new moodle_exception('invaliduser');
        }
        declaration_defaults::save($context, $target, default_form::to_values($data));
        redirect($baseurl, get_string('ddefsaved', 'report_evidencereporter'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    $form->set_data(default_form::from_record($existing) + ['userid' => $userid]);
    $learner = $userid ? core_user::get_user($userid) : null;
    echo $OUTPUT->header();
    echo $OUTPUT->heading($learner ? get_string('ddefforlearner', 'report_evidencereporter', fullname($learner))
        : get_string('ddefaddlearner', 'report_evidencereporter'));
    echo html_writer::div(get_string('ddeflearnerintro', 'report_evidencereporter'), 'mb-3');
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

// Default for everyone (on the main page).
$everyone = declaration_defaults::get((int) $context->id, 0);
$form = new default_form($baseurl, ['contextid' => $context->id, 'userid' => 0, 'action' => '']);
$form->set_data(default_form::from_record($everyone));
if ($data = $form->get_data()) {
    $changed = declaration_defaults::save($context, 0, default_form::to_values($data));
    redirect(
        $baseurl,
        terms::str($changed ? 'ddefsaved' : 'declnochanges'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Import learners' defaults from a CSV file.
$importform = new default_import_form(new moodle_url($baseurl, ['action' => 'import']), ['contextid' => $context->id]);
$importresults = null;
if ($action === 'import' && ($importdata = $importform->get_data())) {
    $importresults = \report_evidencereporter\local\declaration_defaults_import::run(
        $context,
        $importform->get_file_content('csvfile'),
        (string) $importdata->delimiter,
        (string) $importdata->encoding,
        $learners
    );
}

// Page.
echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo html_writer::div(terms::str($iscourse ? 'ddefintrocourse' : 'ddefintrocategory'), 'mb-3');

// What applies from above.
$inherited = [];
foreach (declaration_defaults::get_parents($context) as $parentid => $parent) {
    $records = declaration_defaults::get_for_context((int) $parentid);
    if (!$records) {
        continue;
    }
    $line = html_writer::tag('strong', declaration_defaults::level_name($parent)) . ': ';
    $parts = [];
    if (isset($records[0])) {
        $all = $records[0];
        $parts[] = s(implode(' · ', array_filter([
            $all->ra === null ? '' : 'RA: ' . ((int) $all->ra ? $all->radetails : declarations::ra_none_text()),
            $all->lln === null ? '' : 'LLN: ' . ((int) $all->lln ? $all->llndetails : declarations::lln_none_text()),
        ])));
    }
    $learnercount = count($records) - (isset($records[0]) ? 1 : 0);
    if ($learnercount) {
        $parts[] = get_string('ddefinheritedlearners', 'report_evidencereporter', $learnercount);
    }
    $line .= implode('; ', $parts);
    if (declaration_defaults::can_manage($parent)) {
        $line .= ' ' . html_writer::link(
            new moodle_url('/report/evidencereporter/defaults.php', ['contextid' => $parentid]),
            get_string('ddefview', 'report_evidencereporter')
        );
    }
    $inherited[] = $line;
}
if ($inherited) {
    echo $OUTPUT->heading(get_string('ddefinherited', 'report_evidencereporter'), 4);
    echo html_writer::alist($inherited);
}

// Everyone.
echo $OUTPUT->heading(terms::str($iscourse ? 'ddefeveryonecourse' : 'ddefeveryonecategory'), 4);
if ($everyone) {
    echo html_writer::div(s(declaration_defaults::describe($everyone, $context)), 'small text-muted mb-2');
}
$form->display();

// Individual learners.
echo $OUTPUT->heading(get_string('ddeflearners', 'report_evidencereporter'), 4);
echo html_writer::div(get_string('ddeflearnersintro', 'report_evidencereporter'), 'mb-2');
$records = declaration_defaults::get_for_context((int) $context->id);
unset($records[0]);
if ($records) {
    $table = new html_table();
    $table->attributes['class'] = 'generaltable er-defaults';
    $table->head = [
        get_string('ddeflearner', 'report_evidencereporter'),
        get_string('declra', 'report_evidencereporter'),
        get_string('decllln', 'report_evidencereporter'),
        get_string('ddefbasis', 'report_evidencereporter'),
        get_string('ddefsetby', 'report_evidencereporter'),
        '',
    ];
    foreach ($records as $id => $record) {
        $learner = core_user::get_user($id);
        $setter = $record->usermodified ? core_user::get_user($record->usermodified) : null;
        $answer = function ($value, $details, $none) {
            if ($value === null) {
                return html_writer::span(get_string('ddefnotset', 'report_evidencereporter'), 'text-muted');
            }
            return s((int) $value ? $details : $none);
        };
        $table->data[] = [
            $learner ? fullname($learner) : $id,
            $answer($record->ra, $record->radetails, declarations::ra_none_text()),
            $answer($record->lln, $record->llndetails, declarations::lln_none_text()),
            s($record->basis),
            ($setter ? fullname($setter) : '') . '<br>' .
                \report_evidencereporter\local\dates::datetime((int) $record->timemodified),
            html_writer::link(new moodle_url($baseurl, ['action' => 'edit', 'userid' => $id]), get_string('edit')) . ' · ' .
                html_writer::link(new moodle_url($baseurl, ['action' => 'delete', 'userid' => $id]), get_string('remove')),
        ];
    }
    echo sticky_table::render($table);
} else {
    echo html_writer::div(get_string('ddefnolearners', 'report_evidencereporter'), 'text-muted mb-2');
}
echo $OUTPUT->single_button(
    new moodle_url($baseurl, ['action' => 'edit']),
    get_string('ddefaddlearner', 'report_evidencereporter'),
    'get'
);

// Import.
echo $OUTPUT->heading(get_string('ddefimport', 'report_evidencereporter'), 4);
echo html_writer::div(get_string('ddefimportintro', 'report_evidencereporter'), 'mb-2');
echo html_writer::div(
    html_writer::link(
        new moodle_url($baseurl, ['action' => 'template']),
        $OUTPUT->pix_icon('f/spreadsheet', '') . get_string('ddeftemplate', 'report_evidencereporter')
    ) .
    html_writer::div(html_writer::tag('strong', get_string('ddeftemplatewarning', 'report_evidencereporter')), 'mt-1'),
    'alert alert-warning mb-3'
);
if ($importresults) {
    echo $OUTPUT->notification(get_string('ddefimported', 'report_evidencereporter', (object) [
        'saved' => $importresults->saved, 'skipped' => count($importresults->errors),
    ]), $importresults->errors ? 'warning' : 'success', false);
    if ($importresults->errors) {
        $table = new html_table();
        $table->head = [get_string('ddefimportline', 'report_evidencereporter'), get_string('error')];
        foreach ($importresults->errors as $line => $error) {
            $table->data[] = [$line, s($error)];
        }
        echo sticky_table::render($table);
    }
}
$importform->display();

echo $OUTPUT->footer();
