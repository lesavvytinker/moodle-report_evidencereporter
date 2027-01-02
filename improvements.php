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
 * Continuous improvement register: every improvement, from learner feedback, complaints, industry, staff, audits and
 * validations, with who's responsible, when it's due, what was done and whether it worked.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use report_evidencereporter\local\dates;
use report_evidencereporter\local\improvements;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$action = optional_param('action', '', PARAM_ALPHA);
$status = optional_param('status', 'open', PARAM_ALPHA);
$source = optional_param('source', '', PARAM_ALPHA);
$cmid = optional_param('cmid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);

admin_externalpage_setup('report_evidencereporter_improvements');
require_capability(improvements::CAPABILITY, context_system::instance());
$str = fn($key, $a = null) => terms::str($key, $a);
$url = new moodle_url('/report/evidencereporter/improvements.php', ['status' => $status] + ($source ? ['source' => $source] : []));
$PAGE->set_url($url);
$userlink = function (int $userid): string {
    $user = $userid ? core_user::get_user($userid) : null;
    return $user ? fullname($user) : '-';
};

// Close an improvement, or review whether it worked.
if (in_array($action, ['close', 'review'], true)) {
    require_sesskey();
    $key = required_param('key', PARAM_ALPHANUM);
    if ($action === 'close') {
        improvements::close($key, optional_param('note', '', PARAM_TEXT));
        redirect($url, $str('ciclosed'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    $effective = required_param('effective', PARAM_ALPHA);
    if (in_array($effective, improvements::EFFECTIVE, true)) {
        improvements::review($key, $effective, optional_param('note', '', PARAM_TEXT));
        redirect($url, $str('cireviewed'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    redirect($url);
}

// Raise an improvement (from an assessment's feedback, or from anywhere).
$toolname = '';
if ($cmid) {
    $toolname = improvements::context_label(0, $cmid);
}
$form = new \report_evidencereporter\form\improvement_form(
    new moodle_url($url, $cmid ? ['cmid' => $cmid] : []),
    ['toolname' => $toolname]
);
if ($cmid && !$form->is_submitted()) {
    $form->set_data(['cmid' => $cmid, 'source' => optional_param('from', 'feedback', PARAM_ALPHA),
        'finding' => $str('cifromfeedback', $toolname)]);
}
if ($data = $form->get_data()) {
    improvements::create((object) [
        'source' => $data->source,
        'courseid' => (int) ($data->courseid ?? 0),
        'cmid' => (int) $data->cmid,
        'finding' => $data->finding,
        'action' => $data->actiontext,
        'ownerid' => (int) $data->ownerid,
        'duedate' => (int) ($data->duedate ?? 0),
    ]);
    redirect(
        new moodle_url('/report/evidencereporter/improvements.php'),
        $str('ciadded'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$all = improvements::get_all();
$items = improvements::filter($all, $status, $source);
$efflabel = fn(?string $e) => $e ? $str('cieffective_' . $e) : '';

// Download.
if ($download) {
    $columns = ['raised' => $str('ciraised'), 'source' => $str('cisource'), 'about' => $str('ciabout'),
        'finding' => $str('cifinding'), 'action' => $str('validationaction'), 'owner' => $str('validationactionowner'),
        'due' => $str('validationactiondue'), 'status' => $str('validationactionstatus'), 'done' => $str('validationactiondone'),
        'closed' => $str('ciclosedon'), 'effective' => $str('cieffective'), 'effectivenote' => $str('cieffectivenote'),
        'reviewed' => $str('cireviewedon')];
    $rows = array_map(fn($i) => [
        'raised' => dates::date($i->raised),
        'source' => $i->sourcelabel,
        'about' => $i->context,
        'finding' => $i->finding,
        'action' => $i->action,
        'owner' => $i->ownerid ? $userlink($i->ownerid) : '',
        'due' => $i->duedate ? dates::date($i->duedate) : '',
        'status' => $i->overdue ? $str('cistatus_overdue') : $str('validationactionstatus_' . $i->status),
        'done' => $i->closednote,
        'closed' => $i->timeclosed ? $userlink($i->closedby) . ', ' . dates::date($i->timeclosed) : '',
        'effective' => $efflabel($i->effective),
        'effectivenote' => $i->effectivenote,
        'reviewed' => $i->timereviewed ? $userlink($i->reviewedby) . ', ' . dates::date($i->timereviewed) : '',
    ], $items);
    \report_evidencereporter\local\pdf_document::download_data(
        clean_filename($str('ciregister') . ' ' . date('Y-m-d')),
        $download,
        $columns,
        $rows
    );
    die;
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('ciregister'));
echo html_writer::tag('p', $str('ciintro'));

// Totals, each a filter.
$totals = improvements::totals($all);
$links = [];
foreach (['open', 'overdue', 'toreview', 'closed', 'all'] as $filter) {
    $count = $filter === 'all' ? count($all) : $totals[$filter];
    $label = html_writer::span($count, 'fw-bold me-1') . $str('cifilter_' . $filter);
    $links[] = $filter === $status
        ? html_writer::span($label, 'badge bg-primary p-2 me-2')
        : html_writer::link(new moodle_url('/report/evidencereporter/improvements.php', ['status' => $filter]
            + ($source ? ['source' => $source] : [])), $label, ['class' => 'badge bg-light text-dark border p-2 me-2']);
}
echo html_writer::div(implode('', $links), 'mb-2');
echo html_writer::div($str('cieffectivetotals', $totals), 'small text-muted mb-3');

// Source filter.
$sources = ['' => $str('ciallsources')];
foreach (array_merge(improvements::SOURCES, ['validation', 'preuse']) as $s) {
    $sources[$s] = $str('cisource_' . $s);
}
echo $OUTPUT->single_select(
    new moodle_url('/report/evidencereporter/improvements.php', ['status' => $status]),
    'source',
    $sources,
    $source,
    null
);

if (!$items) {
    echo $OUTPUT->notification($str('cinone'), \core\output\notification::NOTIFY_INFO);
} else {
    $table = new html_table();
    $table->attributes['class'] = 'generaltable er-improvements';
    $table->head = [$str('ciraised'), $str('cisource'), $str('cifinding'), $str('validationaction'),
        $str('validationactionowner'), $str('validationactiondue'), $str('validationactionstatus'), $str('cieffective')];
    foreach ($items as $i) {
        $hidden = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'key', 'value' => $i->key]);
        if ($i->status === 'open') {
            $statuscell = html_writer::span(
                $i->overdue ? $str('cistatus_overdue') : $str('validationactionstatus_open'),
                'badge ' . ($i->overdue ? 'bg-danger' : 'bg-warning text-dark')
            ) . html_writer::tag(
                'form',
                $hidden
                . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'close'])
                . html_writer::empty_tag('input', ['type' => 'text', 'name' => 'note',
                    'class' => 'form-control form-control-sm my-1',
                    'placeholder' => $str('validationactiondone'), 'aria-label' => $str('validationactiondone')])
                . html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-success',
                    'value' => $str('validationactionclose')]),
                ['method' => 'post', 'action' => $url->out(false)]
            );
            $effcell = '';
        } else {
            $statuscell = html_writer::span($str('validationactionstatus_closed'), 'badge bg-success')
                . html_writer::div(s($i->closednote), 'small')
                . html_writer::div(s($userlink($i->closedby) . ', ' . dates::date($i->timeclosed)), 'small text-muted');
            $options = array_combine(improvements::EFFECTIVE, array_map($efflabel, improvements::EFFECTIVE));
            $effcell = ($i->effective ? html_writer::span($efflabel($i->effective), 'badge ' . match ($i->effective) {
                'yes' => 'bg-success', 'no' => 'bg-danger', default => 'bg-secondary'
            })
                . html_writer::div(s($i->effectivenote), 'small')
                . html_writer::div(s($userlink($i->reviewedby) . ', ' . dates::date($i->timereviewed)), 'small text-muted')
                : '')
                . html_writer::tag(
                    'form',
                    $hidden
                    . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'review'])
                    . html_writer::select(
                        $options,
                        'effective',
                        (string) $i->effective,
                        ['' => $str('cieffectivechoose')],
                        ['class' => 'form-select form-select-sm my-1', 'aria-label' => $str('cieffective')]
                    )
                    . html_writer::empty_tag('input', ['type' => 'text', 'name' => 'note',
                        'class' => 'form-control form-control-sm mb-1',
                    'placeholder' => $str('cieffectivenote'), 'aria-label' => $str('cieffectivenote')])
                    . html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-primary',
                    'value' => $str('cireview')]),
                    ['method' => 'post', 'action' => $url->out(false)]
                );
        }
        $sourcecell = ($i->sourceurl ? html_writer::link($i->sourceurl, s($i->sourcelabel)) : s($i->sourcelabel))
            . ($i->context !== '' ? html_writer::div(s($i->context), 'small text-muted') : '');
        $table->data[] = [
            dates::date($i->raised),
            $sourcecell,
            nl2br(s($i->finding)),
            nl2br(s($i->action)),
            s($i->ownerid ? $userlink($i->ownerid) : ''),
            $i->duedate ? dates::date($i->duedate) : '',
            $statuscell,
            $effcell,
        ];
    }
    echo sticky_table::render($table);
    echo $OUTPUT->download_dataformat_selector(
        $str('cidownload'),
        $url->out_omit_querystring(),
        'download',
        ['status' => $status, 'source' => $source]
    );
}

echo html_writer::tag('a', '', ['id' => 'add']);
echo $OUTPUT->heading($str('ciaddheading'), 3, 'mt-4');
$form->display();
echo html_writer::div(html_writer::link(new moodle_url('/report/evidencereporter/validation.php'), $str('validationlog'))
    . ' · ' . html_writer::link(new moodle_url('/report/evidencereporter/schedule.php'), $str('schedule')), 'mt-3');
echo $OUTPUT->footer();
