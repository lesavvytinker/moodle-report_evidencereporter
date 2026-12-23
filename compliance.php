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
 * Compliance dashboard: a qualification (course category) at a glance, a unit at a time or a learner at a time, with
 * everything pulled together and ready to download.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use report_evidencereporter\local\appeals;
use report_evidencereporter\local\compliance;
use report_evidencereporter\local\credentials;
use report_evidencereporter\local\dates;
use report_evidencereporter\local\learner_progress;
use report_evidencereporter\local\terms;
use report_evidencereporter\local\validation;
use report_evidencereporter\output\sticky_table;

$categoryid = optional_param('categoryid', 0, PARAM_INT);
$unitid = optional_param('unitid', 0, PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$show = optional_param('show', '', PARAM_ALPHA);
$search = optional_param('q', '', PARAM_TEXT);
$issue = optional_param('issue', '', PARAM_ALPHA);
$branch = optional_param('branch', 0, PARAM_INT);
$unitsearch = optional_param('uq', '', PARAM_TEXT);
$sort = optional_param('sort', 'light', PARAM_ALPHA);
$dir = optional_param('dir', 'asc', PARAM_ALPHA);
$page = optional_param('page', 0, PARAM_INT);
$perpage = optional_param('perpage', 0, PARAM_INT);
$refresh = optional_param('refresh', 0, PARAM_BOOL);
if ($perpage) {
    set_user_preference('report_evidencereporter_cmperpage', $perpage);
} else {
    $perpage = (int) get_user_preferences('report_evidencereporter_cmperpage', 10);
}
if (!in_array($sort, compliance::SORTS, true)) {
    $sort = 'light';
}
if (!in_array($issue, compliance::ISSUES, true)) {
    $issue = '';
}

admin_externalpage_setup('report_evidencereporter_compliance');
require_capability(validation::CAPABILITY, context_system::instance());
if (!\core_competency\api::is_enabled()) {
    throw new moodle_exception('competenciesarenotenabled', 'core_competency');
}
if (!$categoryid) {
    $categoryid = (int) get_user_preferences('report_evidencereporter_cmcategory', 0);
    if ($categoryid && !core_course_category::get($categoryid, IGNORE_MISSING)) {
        $categoryid = 0;
    }
} else {
    set_user_preference('report_evidencereporter_cmcategory', $categoryid);
}
$str = fn($key, $a = null) => terms::str($key, $a);
$base = new moodle_url('/report/evidencereporter/compliance.php', $categoryid ? ['categoryid' => $categoryid] : []);
$url = new moodle_url($base, array_filter(['unitid' => $unitid, 'userid' => $userid]));
$PAGE->set_url($url);
$PAGE->set_title($str('cmtitle'));
$badge = function (string $level) use ($str): string {
    $class = ['red' => 'bg-danger', 'amber' => 'bg-warning text-dark', 'green' => 'bg-success'][$level];
    return html_writer::span($str('cmlevel_' . $level), 'badge ' . $class);
};
$name = fn(int $id) => ($u = core_user::get_user($id)) ? fullname($u) : '-';

// Only the unit being looked at is checked in full; the list uses cached summaries (built a few units at a time).
$rows = $categoryid && $unitid ? compliance::units($categoryid, null, [$unitid]) : [];
if ($unitid && isset($rows[$unitid])) {
    compliance::remember($rows[$unitid], $categoryid);
}
// Check every unit again.
if ($categoryid && $refresh && confirm_sesskey()) {
    compliance::forget($categoryid);
    redirect(new moodle_url($base, array_filter(['show' => $show, 'issue' => $issue, 'branch' => $branch, 'uq' => $unitsearch,
        'sort' => $sort, 'dir' => $dir])));
}

// Downloads and queued packs for a unit.
if ($unitid && isset($rows[$unitid]) && $action && confirm_sesskey()) {
    if ($action === 'pack') {
        [$zippath, $filename] = compliance::build_unit_pack($categoryid, $unitid, (bool) optional_param('redact', 0, PARAM_BOOL));
        send_temp_file($zippath, $filename);
    }
    if ($action === 'learnerpacks') {
        $which = optional_param('which', 'all', PARAM_ALPHA);
        $learners = compliance::learner_statuses($rows[$unitid]);
        if ($which !== 'all') {
            $learners = array_filter($learners, fn($l) => $l->status === $which);
        }
        $parts = compliance::queue_learner_packs(
            $categoryid,
            $unitid,
            array_keys($learners),
            (bool) optional_param('includefeedback', 1, PARAM_BOOL),
            (bool) optional_param('redact', 0, PARAM_BOOL)
        );
        redirect(
            $url,
            $parts ? $str('cmpacksqueued', (object) ['learners' => count($learners), 'url' =>
                (new moodle_url('/report/evidencereporter/bulk.php'))->out(false)]) : $str('cmnolearners'),
            null,
            $parts ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
        );
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('cmtitle'));

// Choose the qualification.
$categories = core_course_category::make_categories_list('moodle/category:viewcourselist');
echo html_writer::start_tag('form', ['method' => 'get', 'action' => (new moodle_url('/report/evidencereporter/compliance.php'))
    ->out_omit_querystring(), 'class' => 'mb-3']);
echo html_writer::label($str('cmcategory'), 'cm-category', false, ['class' => 'form-label fw-bold']);
echo html_writer::start_div('d-flex flex-wrap gap-2 align-items-center');
echo html_writer::select($categories, 'categoryid', $categoryid, ['' => $str('cmchoosecategory')], ['id' => 'cm-category',
    'class' => 'form-select form-select-lg', 'style' => 'max-width: 48rem; min-width: 20rem']);
echo html_writer::tag('button', $str('cmshowcategory'), ['type' => 'submit', 'class' => 'btn btn-primary btn-lg']);
echo html_writer::end_div();
echo html_writer::end_tag('form');
if (!$categoryid) {
    echo html_writer::tag('p', $str('cmintro'));
    echo $OUTPUT->footer();
    exit;
}
$links = [
    [new moodle_url('/report/evidencereporter/schedule.php', ['categoryid' => $categoryid]), $str('schedule')],
    [new moodle_url('/report/evidencereporter/validation.php'), $str('validationlog')],
    [new moodle_url('/report/evidencereporter/sampling.php'), $str('sampling')],
    [new moodle_url('/report/evidencereporter/improvements.php'), $str('ciregister')],
    [new moodle_url('/report/evidencereporter/bulk.php'), $str('bulkdownloads')],
    [new moodle_url('/report/evidencereporter/exports.php'), $str('exportregister')],
];
echo html_writer::div(implode(' ', array_map(
    fn($l) => html_writer::link($l[0], $l[1], ['class' => 'btn btn-outline-secondary']),
    $links
)), 'd-flex flex-wrap gap-2 mb-3');

if ($userid) {
    // One learner: every unit in the qualification, with their summary and evidence pack.
    $learner = core_user::get_user($userid, '*', MUST_EXIST);
    $inscope = [];
    foreach (\report_evidencereporter\local\validation_schedule::get_units($categoryid) as $unit) {
        foreach ($unit->courseids as $courseid) {
            $inscope[$courseid] = true;
        }
    }
    echo html_writer::link($base, '← ' . $str('cmback'));
    echo $OUTPUT->heading(fullname($learner), 3);
    $summaryurl = new moodle_url('/report/evidencereporter/print.php', ['userid' => $userid]);
    echo html_writer::div(
        html_writer::link($summaryurl, $str('cmsummary'), ['class' => 'btn btn-secondary btn-sm me-2'])
            . html_writer::link(
                new moodle_url('/report/evidencereporter/pack.php', ['userid' => $userid, 'sesskey' => sesskey()]),
                $str('cmpackall'),
                ['class' => 'btn btn-primary btn-sm']
            ),
        'mb-3'
    );
    $table = new html_table();
    $table->head = [get_string('course'), $str('scheduleunit'), get_string('status'), $str('cmassessments'), ''];
    $table->attributes['class'] = 'generaltable';
    foreach (learner_progress::for_user($userid) as $course) {
        if (!isset($inscope[$course->courseid])) {
            continue;
        }
        foreach ($course->units as $unit) {
            $table->data[] = [
                s($course->name),
                s($unit->name),
                s($unit->label) . ($unit->note !== '' ? ' (' . s($unit->note) . ')' : ''),
                implode('<br>', array_map(fn($a) => s($a->name) . ': ' . s($a->label), $unit->assessments)),
                html_writer::link(
                    new moodle_url('/report/evidencereporter/print.php', ['userid' => $userid, 'scope' => 'unit',
                        'competencyid' => $unit->id]),
                    $str('cmsummary')
                ) . '<br>' . html_writer::link(
                    new moodle_url('/report/evidencereporter/pack.php', ['userid' => $userid, 'scope' => 'unit',
                        'competencyid' => $unit->id, 'sesskey' => sesskey()]),
                    $str('cmpack')
                ),
            ];
        }
    }
    echo $table->data ? sticky_table::render($table) : $OUTPUT->notification($str('cmlearnernounits'), 'info');
    echo $OUTPUT->footer();
    exit;
}

if ($unitid && isset($rows[$unitid])) {
    // One unit: everything about it, pulled together.
    $row = $rows[$unitid];
    echo html_writer::link($base, '← ' . $str('cmback'));
    echo $OUTPUT->heading(s($row->unit->label) . ' ' . $badge($row->level), 3);
    echo html_writer::tag('p', s(implode(', ', $row->courses)), ['class' => 'text-muted']);

    // The checks.
    $table = new html_table();
    $table->head = [$str('cmcheck'), $str('cmfinding'), $str('cmlevel')];
    $table->attributes['class'] = 'generaltable';
    foreach (compliance::checks($row) as $check) {
        $table->data[] = [s($check['label']), s($check['value']), $badge($check['level'])];
    }
    echo sticky_table::render($table);

    // Pull it together.
    echo html_writer::start_div('card mb-4');
    echo html_writer::start_div('card-body');
    echo html_writer::tag('h4', $str('cmpulltogether'), ['class' => 'h5']);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'mb-3']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'pack']);
    echo html_writer::tag('p', $str('cmpackhelp'), ['class' => 'small mb-1']);
    echo html_writer::div(html_writer::checkbox('redact', 1, false, ' ' . $str('cmredact')), 'mb-2');
    echo html_writer::tag('button', $str('cmdownloadpack'), ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::end_tag('form');
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'learnerpacks']);
    echo html_writer::tag('p', $str('cmlearnerpackshelp'), ['class' => 'small mb-1']);
    $which = ['all' => $str('cmwhich_all')];
    foreach (compliance::LEARNER_STATUSES as $status) {
        $which[$status] = $str('cmwhich_' . $status);
    }
    echo html_writer::div(
        html_writer::label($str('cmwhich'), 'cm-which', true, ['class' => 'me-2'])
            . html_writer::select(
                $which,
                'which',
                'all',
                false,
                ['id' => 'cm-which', 'class' => 'form-select d-inline-block w-auto']
            ),
        'mb-2'
    );
    echo html_writer::div(html_writer::checkbox('includefeedback', 1, true, ' ' . $str('includefeedback')), 'mb-1');
    echo html_writer::div(html_writer::checkbox('redact', 1, false, ' ' . $str('cmredact')), 'mb-2');
    echo html_writer::tag('button', $str('cmqueuepacks'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
    echo html_writer::end_tag('form');
    echo html_writer::end_div();
    echo html_writer::end_div();

    // Assessment tools.
    echo $OUTPUT->heading($str('cmsection_tools'), 4);
    $table = new html_table();
    $table->head = [$str('cmtool'), get_string('course'), $str('cmversion'), $str('cmreview'), ''];
    $table->attributes['class'] = 'generaltable';
    foreach ($row->cms as $cmid => $cm) {
        $status = validation::tool_status($cmid);
        $review = validation::latest_preuse($cmid);
        $level = $status->status === 'reviewed' ? 'green' : 'red';
        $table->data[] = [
            html_writer::link(
                $cm->url ?? new moodle_url('/mod/' . $cm->modname . '/view.php', ['id' => $cmid]),
                $cm->get_formatted_name()
            ),
            s(format_string(get_course($cm->course)->shortname)),
            s($status->version !== '' ? $status->version : '-'),
            $badge($level) . ' ' . s($status->line),
            html_writer::link(
                new moodle_url('/report/evidencereporter/assessorguide.php', ['cmid' => $cmid]),
                $str('cmguide')
            ) . ($review ? '<br>' . html_writer::link(
                new moodle_url('/report/evidencereporter/validation.php', ['id' => $review->id]),
                $str('cmopenreview')
            ) : ''),
        ];
    }
    echo $table->data ? sticky_table::render($table) : $OUTPUT->notification($str('cmreason_notools'), 'warning');

    // Mapping.
    echo $OUTPUT->heading($str('cmsection_mapping'), 4);
    $items = [];
    foreach ($row->courseids as $courseid) {
        $items[] = html_writer::link(
            new moodle_url('/report/evidencereporter/mapping.php', ['courseid' => $courseid, 'unitid' => $unitid]),
            format_string(get_course($courseid)->fullname)
        );
    }
    echo html_writer::alist($items);

    // Validations and reviews.
    echo $OUTPUT->heading($str('cmsection_validations'), 4);
    $table = new html_table();
    $table->head = [$str('cmvalidation'), $str('cmkind'), get_string('status'), $str('validationfinalisedon')];
    $table->attributes['class'] = 'generaltable';
    foreach (compliance::validations($unitid, array_keys($row->cms)) as $v) {
        $final = validation::is_final($v);
        $table->data[] = [
            html_writer::link(new moodle_url('/report/evidencereporter/validation.php', ['id' => $v->id]), format_string($v->name)),
            $str($v->type === validation::TYPE_PRE ? 'cmkind_pre' : 'cmkind_post'),
            $str($final ? 'validationstatus_final' : 'validationstatus_draft') . (validation::not_independent($v)
                ? ' ' . html_writer::span(
                    get_string('validationnotindependent_short', 'report_evidencereporter'),
                    'badge bg-danger text-white'
                ) : ''),
            $final ? dates::date((int) $v->timefinalised) : '',
        ];
    }
    echo $table->data ? sticky_table::render($table) : html_writer::tag('p', $str('cmnovalidations'), ['class' => 'text-muted']);
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/report/evidencereporter/schedule.php', ['categoryid' => $categoryid]),
        $str('cmscheduleline', (object) ['status' => $str('schedulestatus_' . $row->status),
            'risk' => $row->risk ? $str('schedulerisk_' . $row->risk) : $str('schedulenotrated')])
    ), ['class' => 'small']);

    // Assessors.
    echo $OUTPUT->heading($str('cmsection_assessors'), 4);
    $table = new html_table();
    $table->head = [get_string('fullnameuser'), $str('cmcredentials'), $str('cmcredentialstatus')];
    $table->attributes['class'] = 'generaltable';
    foreach ($row->assessors as $assessorid => $status) {
        $level = $status === null ? 'amber' : ($status === credentials::CURRENT ? 'green' : 'red');
        $table->data[] = [s($name($assessorid)), s(credentials::plain($assessorid, time())),
            $badge($level) . ' ' . s($status ? $str('cmcredstatus_' . $status) : $str('cmcredstatus_none'))];
    }
    echo $table->data ? sticky_table::render($table) : html_writer::tag('p', $str('cmnoassessors'), ['class' => 'text-muted']);

    // Improvements.
    echo $OUTPUT->heading($str('cmsection_improvements'), 4);
    $table = new html_table();
    $table->head = [$str('cisource'), $str('cifinding'), $str('cmaction'), $str('cmdue')];
    $table->attributes['class'] = 'generaltable';
    foreach ($row->improvements as $item) {
        $table->data[] = [
            $item->sourceurl ? html_writer::link($item->sourceurl, s($item->sourcelabel)) : s($item->sourcelabel),
            s($item->finding),
            s($item->action),
            ($item->duedate ? s(dates::date($item->duedate)) : '') . ($item->overdue ? ' ' . $badge('red') : ''),
        ];
    }
    echo $table->data ? sticky_table::render($table) : html_writer::tag('p', $str('cmnoimprovements'), ['class' => 'text-muted']);

    // Appeals.
    echo $OUTPUT->heading($str('appeals'), 4);
    $table = new html_table();
    $table->head = [$str('appeallodged'), get_string('fullnameuser'), $str('appealsubject'), get_string('status'),
        $str('appealdue')];
    $table->attributes['class'] = 'generaltable';
    foreach ($row->appeals as $appeal) {
        $learner = core_user::get_user($appeal->userid);
        $open = in_array($appeal->status, appeals::OPEN, true);
        $overdue = appeals::overdue($appeal);
        $table->data[] = [
            s(dates::date((int) $appeal->timelodged)),
            html_writer::link(
                new moodle_url('/report/evidencereporter/appeals.php', ['id' => $appeal->id]),
                s($learner ? fullname($learner) : '')
            ),
            s(appeals::subject($appeal)),
            s(appeals::status_text($appeal)),
            ($open ? s(dates::date((int) $appeal->duedate)) : '') . ($overdue ? ' ' . $badge('red') : ''),
        ];
    }
    echo $table->data ? sticky_table::render($table) : html_writer::tag('p', $str('appealsnone'), ['class' => 'text-muted']);

    // Learners.
    echo $OUTPUT->heading($str('cmsection_learners'), 4);
    $table = new html_table();
    $table->head = [get_string('fullnameuser'), get_string('courses'), get_string('status'), ''];
    $table->attributes['class'] = 'generaltable';
    foreach (compliance::learner_statuses($row) as $learnerid => $learner) {
        $table->data[] = [
            html_writer::link(new moodle_url($base, ['userid' => $learnerid]), fullname($learner->user)),
            s(implode(', ', array_map(fn($id) => format_string(get_course($id)->shortname), $learner->courseids))),
            s($str('cmls_' . $learner->status)),
            html_writer::link(new moodle_url('/report/evidencereporter/print.php', ['userid' => $learnerid, 'scope' => 'unit',
                'competencyid' => $unitid]), $str('cmsummary')) . ' · ' . html_writer::link(
                    new moodle_url('/report/evidencereporter/pack.php', ['userid' => $learnerid, 'scope' => 'unit',
                        'competencyid' => $unitid, 'sesskey' => sesskey()]),
                    $str('cmpack')
                ),
        ];
    }
    echo $table->data ? sticky_table::render($table) : html_writer::tag('p', $str('cmnolearners'), ['class' => 'text-muted']);
    echo $OUTPUT->footer();
    exit;
}

// The qualification at a glance, from each unit's cached summary.
$summaries = compliance::summaries($categoryid, 15);
if (!$summaries->total) {
    echo $OUTPUT->notification($str('cmnounits'), 'info');
    echo $OUTPUT->footer();
    exit;
}
$allrows = $summaries->rows;
if ($summaries->pending) {
    $a = (object) ['done' => count($allrows), 'total' => $summaries->total];
    echo $OUTPUT->notification($str('cmchecking', $a), 'info', false);
    $PAGE->requires->js_init_code('setTimeout(function() { window.location.reload(); }, 1500);');
}
$totals = compliance::totals_from_summaries($allrows);
$tile = fn(string $value, string $label, string $class = '') => html_writer::div(html_writer::div(
    html_writer::div($value, 'h3 mb-0') . html_writer::div($label, 'small'),
    'card-body p-2'
), 'card text-center ' . $class);
echo html_writer::div(
    $tile($totals->red, $str('cmtile_red'), $totals->red ? 'border-danger' : '')
        . $tile($totals->amber, $str('cmtile_amber'), $totals->amber ? 'border-warning' : '')
        . $tile($totals->green, $str('cmtile_green'), 'border-success')
        . $tile($totals->notreviewed, $str('cmtile_notreviewed'))
        . $tile($totals->gaps, $str('cmtile_gaps'))
        . $tile($totals->overdue, $str('cmtile_overdue'))
        . $tile($totals->credentialissues, $str('cmtile_credentials'))
        . $tile(
            $totals->openactions . ($totals->overdueactions ? ' (' . $totals->overdueactions . ')' : ''),
            $str('cmtile_actions')
        )
        . $tile($totals->appeals, $str('cmtile_appeals'))
        . $tile($totals->competent, $str('cmtile_competent', $totals->learners)),
    'd-flex flex-wrap gap-2 mb-2 er-cm-tiles'
);
echo html_writer::div(
    s($str('cmcheckedat', dates::datetime((int) $summaries->checkedat))) . ' '
        . html_writer::link(
            new moodle_url($base, ['refresh' => 1, 'sesskey' => sesskey()]),
            $str('cmrefresh'),
            ['class' => 'btn btn-outline-secondary btn-sm ms-2']
        ),
    'small text-muted mb-3'
);

// Find a learner.
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $base->out_omit_querystring(), 'class' => 'mb-3 d-flex gap-2']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'categoryid', 'value' => $categoryid]);
echo html_writer::label($str('cmfindlearner'), 'cm-q', false, ['class' => 'visually-hidden']);
echo html_writer::empty_tag('input', ['type' => 'search', 'name' => 'q', 'id' => 'cm-q', 'value' => $search,
    'class' => 'form-control', 'style' => 'max-width: 24rem', 'placeholder' => $str('cmfindlearner')]);
echo html_writer::tag('button', get_string('search'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
echo html_writer::end_tag('form');
if ($search !== '') {
    $found = compliance::find_learners($categoryid, $search);
    $items = array_map(fn($u) => html_writer::link(new moodle_url($base, ['userid' => $u->id]), fullname($u))
        . ' <span class="text-muted small">' . s($u->email) . '</span>', array_slice($found, 0, 30, true));
    echo $items ? html_writer::alist($items) : html_writer::tag('p', $str('cmnomatch'), ['class' => 'text-muted']);
}

// Filters.
$params = array_filter(['show' => $show, 'issue' => $issue, 'branch' => $branch, 'uq' => $unitsearch, 'sort' => $sort,
    'dir' => $dir]);
$listurl = new moodle_url($base, $params);
$branches = [];
foreach ($allrows as $r) {
    $branches += $r->branches;
}
asort($branches);
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $base->out_omit_querystring(),
    'class' => 'card card-body mb-3 er-cm-filters']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'categoryid', 'value' => $categoryid]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sort', 'value' => $sort]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'dir', 'value' => $dir]);
echo html_writer::start_div('d-flex flex-wrap gap-3 align-items-end');
$field = function (string $label, string $id, string $control): string {
    return html_writer::div(html_writer::label($label, $id, false, ['class' => 'form-label small mb-1']) . $control);
};
$lights = ['' => $str('cmshow_all'), 'red' => $str('cmlevel_red'), 'amber' => $str('cmlevel_amber'),
    'green' => $str('cmlevel_green')];
echo $field($str('cmfilter_light'), 'cm-show', html_writer::select($lights, 'show', $show, false, ['id' => 'cm-show',
    'class' => 'form-select']));
$issues = ['' => $str('cmissue_any')];
foreach (compliance::ISSUES as $key) {
    $issues[$key] = $str('cmissue_' . $key);
}
echo $field($str('cmfilter_issue'), 'cm-issue', html_writer::select($issues, 'issue', $issue, false, ['id' => 'cm-issue',
    'class' => 'form-select']));
if (count($branches) > 1) {
    echo $field($str('cmfilter_branch'), 'cm-branch', html_writer::select(
        [0 => $str('cmbranch_all')] + $branches,
        'branch',
        $branch,
        false,
        ['id' => 'cm-branch', 'class' => 'form-select', 'style' => 'max-width: 28rem']
    ));
}
echo $field($str('cmfilter_unit'), 'cm-uq', html_writer::empty_tag('input', ['type' => 'search', 'name' => 'uq', 'id' => 'cm-uq',
    'value' => $unitsearch, 'class' => 'form-control', 'placeholder' => $str('cmfilter_unitplaceholder')]));
echo $field($str('cmperpage'), 'cm-perpage', html_writer::select(
    [10 => 10, 25 => 25, 50 => 50, 100 => 100, 100000 => get_string('all')],
    'perpage',
    $perpage,
    false,
    ['id' => 'cm-perpage', 'class' => 'form-select']
));
echo html_writer::div(
    html_writer::tag('button', $str('cmapplyfilters'), ['type' => 'submit', 'class' => 'btn btn-primary'])
        . ' ' . html_writer::link($base, $str('cmclearfilters'), ['class' => 'btn btn-outline-secondary'])
);
echo html_writer::end_div();
echo html_writer::end_tag('form');

$filtered = compliance::filter_sort(
    $allrows,
    ['light' => $show, 'issue' => $issue, 'branch' => $branch, 'unit' => $unitsearch],
    $sort,
    $dir === 'desc'
);
$count = count($filtered);
$perpage = max(10, $perpage);
$page = max(0, min($page, (int) floor(max(0, $count - 1) / $perpage)));
$pagerows = array_slice($filtered, $page * $perpage, $perpage, true);
echo html_writer::tag('p', $str('cmshowing', (object) ['from' => $count ? $page * $perpage + 1 : 0,
    'to' => $page * $perpage + count($pagerows), 'count' => $count, 'total' => $summaries->total]), ['class' => 'small mb-1']);

// Column headings sort the list; again to reverse.
$heading = function (string $key, string $label) use ($listurl, $sort, $dir, $str): string {
    $next = $sort === $key && $dir === 'asc' ? 'desc' : 'asc';
    $arrow = $sort === $key ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';
    return html_writer::link(new moodle_url($listurl, ['sort' => $key, 'dir' => $next, 'page' => 0]), $label . $arrow, [
        'title' => $str('cmsortby', $label)]);
};
$table = new html_table();
$table->head = [
    $heading('light', $str('cmcol_light')),
    $heading('unit', $str('scheduleunit')),
];
if (count($branches) > 1) {
    $table->head[] = $heading('qualification', $str('cmcol_qualification'));
}
$table->head = array_merge($table->head, [
    $heading('tools', $str('cmcol_tools')),
    $heading('gaps', $str('cmcol_mapping')),
    $heading('validation', $str('cmcol_validation')),
    $heading('assessors', $str('cmcol_assessors')),
    $heading('actions', $str('cmcol_actions')),
    $heading('appeals', $str('appeals')),
    $heading('learners', $str('cmcol_learners')),
    $str('cmcol_why'),
]);
$table->attributes['class'] = 'generaltable er-cm-units';
foreach ($pagerows as $id => $r) {
    $cells = [
        $badge($r->level),
        html_writer::link(new moodle_url($base, ['unitid' => $id]), s($r->label))
            . html_writer::div(s(implode(', ', $r->courses)), 'small text-muted'),
    ];
    if (count($branches) > 1) {
        $cells[] = s(implode(', ', $r->branches));
    }
    $cells = array_merge($cells, [
        $str('cmcell_tools', (object) ['reviewed' => $r->tools - $r->toolsnotreviewed, 'tools' => $r->tools]),
        $r->gaps ? $str('cmreason_gaps', $r->gaps) : '✓',
        s($str('schedulestatus_' . $r->status)) . ($r->due ? html_writer::div(
            s($str('cmvalue_due', dates::date($r->due))),
            'small text-muted'
        ) : ''),
        $r->credentialissues ? $str('cmreason_credentials', $r->credentialissues) : $r->assessors,
        $r->actions . ($r->overdueactions ? ' (' . $str('cmoverduen', $r->overdueactions) . ')' : ''),
        $r->appealsopen . ($r->appealsoverdue ? ' (' . $str('cmoverduen', $r->appealsoverdue) . ')' : ''),
        $str('cmcell_learners', (object) ['competent' => $r->competent, 'learners' => count($r->learnerids)]),
        html_writer::tag('small', s(implode('; ', $r->reasons))),
    ]);
    $table->data[] = $cells;
}
echo $table->data ? sticky_table::render($table) : html_writer::tag('p', $str('cmnomatchunits'), ['class' => 'text-muted']);
echo $OUTPUT->paging_bar($count, $page, $perpage, $listurl);
echo $OUTPUT->footer();
