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
 * Master validation schedule: a row per unit in a category, the data bearing on its risk first, the manager's risk
 * rating beside it, and when it's next due.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use report_evidencereporter\local\dates;
use report_evidencereporter\local\terms;
use report_evidencereporter\local\validation;
use report_evidencereporter\local\validation_schedule;
use report_evidencereporter\output\sticky_table;

$categoryid = optional_param('categoryid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$download = optional_param('download', '', PARAM_ALPHA);

admin_externalpage_setup('report_evidencereporter_validationschedule');
require_capability(validation::CAPABILITY, context_system::instance());
if (!\core_competency\api::is_enabled()) {
    throw new moodle_exception('competenciesarenotenabled', 'core_competency');
}
$str = fn($key, $a = null) => terms::str($key, $a);
$url = new moodle_url('/report/evidencereporter/schedule.php', $categoryid ? ['categoryid' => $categoryid] : []);
$PAGE->set_url($url);
$userlink = function (int $userid): string {
    $user = $userid ? core_user::get_user($userid) : null;
    return $user ? fullname($user) : '-';
};

// Rate a unit.
if ($action === 'rate' && $categoryid) {
    require_sesskey();
    $risk = required_param('risk', PARAM_ALPHA);
    if (in_array($risk, validation_schedule::RISKS, true)) {
        validation_schedule::rate(required_param('unitid', PARAM_INT), $risk, optional_param('notes', '', PARAM_TEXT));
        redirect($url, $str('schedulerated'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    redirect($url);
}

$rows = $categoryid ? validation_schedule::sort(validation_schedule::build($categoryid)) : [];
$statuslabel = fn(string $status) => $str('schedulestatus_' . $status);
$risklabel = fn(?string $risk) => $risk ? $str('schedulerisk_' . $risk) : $str('schedulenotrated');
$nsrate = fn($row) => $row->nsrate === null ? '-' : $str('schedulensrate', ['rate' => $row->nsrate, 'graded' => $row->graded]);

// Download.
if ($download && $categoryid) {
    $columns = ['unit' => $str('scheduleunit'), 'courses' => get_string('courses'), 'last' => $str('schedulelast'),
        'disagree' => $str('scheduledisagree'), 'tools' => $str('scheduletools'), 'notreviewed' => $str('schedulenotreviewed'),
        'changed' => $str('schedulechanged'), 'ns' => $str('schedulens'), 'risk' => $str('schedulerisk'),
        'why' => $str('scheduleriskwhy'), 'ratedby' => $str('scheduleratedby'), 'years' => $str('scheduleyears'),
        'due' => $str('scheduledue'), 'status' => $str('schedulestatus')];
    $data = [];
    foreach ($rows as $row) {
        $data[] = [
            'unit' => $row->unit->label,
            'courses' => implode(', ', $row->courses),
            'last' => $row->lastvalidated ? dates::date($row->lastvalidated) : '',
            'disagree' => $row->lastvalidated ? $row->disagreements : '',
            'tools' => $row->tools,
            'notreviewed' => $row->toolsnotreviewed,
            'changed' => $row->lastvalidated ? $row->toolschanged : '',
            'ns' => $nsrate($row),
            'risk' => $risklabel($row->risk),
            'why' => $row->rating ? $row->rating->notes : '',
            'ratedby' => $row->rating ? $userlink((int) $row->rating->userid) . ', ' . dates::date((int) $row->rating->timecreated)
                : '',
            'years' => $row->years,
            'due' => $row->due ? dates::date($row->due) : $str('scheduleduenow'),
            'status' => $statuslabel($row->status),
        ];
    }
    $name = clean_filename($str('schedule') . ' ' . core_course_category::get($categoryid)->get_formatted_name());
    \report_evidencereporter\local\pdf_document::download_data($name, $download, $columns, $data);
    die;
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('schedule'));
echo html_writer::tag('p', $str('scheduleintro', [
    'high' => validation_schedule::years('high'),
    'medium' => validation_schedule::years('medium'),
    'low' => validation_schedule::years('low'),
]));
echo $OUTPUT->single_select(
    new moodle_url('/report/evidencereporter/schedule.php'),
    'categoryid',
    core_course_category::make_categories_list(),
    $categoryid,
    ['' => $str('schedulechoosecategory')]
);
if (!$categoryid) {
    echo $OUTPUT->footer();
    die;
}
if (!$rows) {
    echo $OUTPUT->notification($str('schedulenounits'), \core\output\notification::NOTIFY_INFO);
    echo $OUTPUT->footer();
    die;
}

// Totals.
$counts = array_count_values(array_map(fn($r) => $r->status, $rows));
$totals = [];
foreach (['never', 'overdue', 'duesoon', 'ok'] as $status) {
    $totals[] = html_writer::span(($counts[$status] ?? 0) . ' ' . $statuslabel($status), 'me-3');
}
$unrated = count(array_filter($rows, fn($r) => !$r->risk));
$totals[] = html_writer::span($unrated . ' ' . $str('schedulenotrated'), 'me-3');
echo html_writer::div(implode('', $totals), 'mb-2');

$badge = ['never' => 'bg-danger', 'overdue' => 'bg-danger', 'duesoon' => 'bg-warning text-dark', 'ok' => 'bg-success'];
$table = new html_table();
$table->attributes['class'] = 'generaltable er-schedule';
$table->head = [$str('scheduleunit'), $str('schedulelast'), $str('scheduletoolsheading'), $str('schedulens'),
    $str('schedulerisk'), $str('scheduledue')];
foreach ($rows as $unitid => $row) {
    // The data first.
    $last = $row->lastvalidated
        ? html_writer::link(
            new moodle_url('/report/evidencereporter/validation.php', ['id' => $row->lastvalidationid]),
            dates::date($row->lastvalidated)
        )
            . html_writer::div(
                $str('scheduledisagreecount', $row->disagreements),
                'small ' . ($row->disagreements ? 'text-danger fw-bold' : 'text-muted')
            )
        : html_writer::span($str('schedulenever'), 'text-danger');
    $tools = html_writer::div($str('scheduletoolscount', $row->tools), 'small')
        . html_writer::div(
            $str('schedulenotreviewedcount', $row->toolsnotreviewed),
            'small ' . ($row->toolsnotreviewed ? 'text-danger fw-bold' : 'text-muted')
        )
        . ($row->lastvalidated ? html_writer::div(
            $str('schedulechangedcount', $row->toolschanged),
            'small ' . ($row->toolschanged ? 'text-warning fw-bold' : 'text-muted')
        ) : '');
    // The rating.
    $form = html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'er-riskform'])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'rate'])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'unitid', 'value' => $unitid])
        . html_writer::select(
            array_combine(validation_schedule::RISKS, array_map($risklabel, validation_schedule::RISKS)),
            'risk',
            (string) $row->risk,
            ['' => $str('schedulenotrated')],
            ['class' => 'form-select form-select-sm mb-1', 'aria-label' => $str('schedulerisk')]
        )
        . html_writer::empty_tag('input', ['type' => 'text', 'name' => 'notes', 'class' => 'form-control form-control-sm mb-1',
            'value' => $row->rating ? $row->rating->notes : '', 'placeholder' => $str('scheduleriskwhy'),
            'aria-label' => $str('scheduleriskwhy')])
        . html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-primary',
            'value' => $str('schedulesaverisk')])
        . html_writer::end_tag('form')
        . ($row->rating ? html_writer::div($str('schedulerated_by', ['name' => $userlink((int) $row->rating->userid),
            'date' => dates::date((int) $row->rating->timecreated)]), 'small text-muted') : '');
    $due = html_writer::span($statuslabel($row->status), 'badge ' . $badge[$row->status])
        . html_writer::div($row->due ? dates::date($row->due) : $str('scheduleduenow'), 'small')
        . html_writer::div($str('scheduleevery', $row->years), 'small text-muted');
    $table->data[] = [
        html_writer::tag('strong', s($row->unit->label)) . html_writer::div(s(implode(', ', $row->courses)), 'small text-muted'),
        $last,
        $tools,
        $nsrate($row),
        $form,
        $due,
    ];
}
echo sticky_table::render($table);
echo $OUTPUT->download_dataformat_selector(
    $str('scheduledownload'),
    $url->out_omit_querystring(),
    'download',
    ['categoryid' => $categoryid]
);
echo html_writer::div(
    html_writer::link(new moodle_url('/report/evidencereporter/validation.php'), $str('validationlog')),
    'mt-3'
);
echo $OUTPUT->footer();
