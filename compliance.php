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
use report_evidencereporter\local\validation;

$categoryid = optional_param('categoryid', 0, PARAM_INT);
$unitid = optional_param('unitid', 0, PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$show = optional_param('show', '', PARAM_ALPHA);
$search = optional_param('q', '', PARAM_TEXT);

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
$str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
$base = new moodle_url('/report/evidencereporter/compliance.php', $categoryid ? ['categoryid' => $categoryid] : []);
$url = new moodle_url($base, array_filter(['unitid' => $unitid, 'userid' => $userid]));
$PAGE->set_url($url);
$PAGE->set_title($str('cmtitle'));
$badge = function (string $level) use ($str): string {
    $class = ['red' => 'bg-danger', 'amber' => 'bg-warning text-dark', 'green' => 'bg-success'][$level];
    return html_writer::span($str('cmlevel_' . $level), 'badge ' . $class);
};
$name = fn(int $id) => ($u = core_user::get_user($id)) ? fullname($u) : '-';

$rows = $categoryid ? compliance::units($categoryid) : [];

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
$select = new single_select(
    new moodle_url('/report/evidencereporter/compliance.php'),
    'categoryid',
    $categories,
    $categoryid,
    ['' => $str('cmchoosecategory')]
);
$select->set_label($str('cmcategory'));
echo html_writer::div($OUTPUT->render($select), 'mb-3');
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
echo html_writer::div(implode(' · ', array_map(fn($l) => html_writer::link($l[0], $l[1]), $links)), 'small mb-3');

if ($userid) {
    // One learner: every unit in the qualification, with their summary and evidence pack.
    $learner = core_user::get_user($userid, '*', MUST_EXIST);
    $inscope = [];
    foreach ($rows as $row) {
        foreach ($row->courseids as $courseid) {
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
    echo $table->data ? html_writer::table($table) : $OUTPUT->notification($str('cmlearnernounits'), 'info');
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
    echo html_writer::table($table);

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
    echo $table->data ? html_writer::table($table) : $OUTPUT->notification($str('cmreason_notools'), 'warning');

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
            $str($final ? 'validationstatus_final' : 'validationstatus_draft'),
            $final ? dates::date((int) $v->timefinalised) : '',
        ];
    }
    echo $table->data ? html_writer::table($table) : html_writer::tag('p', $str('cmnovalidations'), ['class' => 'text-muted']);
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
    echo $table->data ? html_writer::table($table) : html_writer::tag('p', $str('cmnoassessors'), ['class' => 'text-muted']);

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
    echo $table->data ? html_writer::table($table) : html_writer::tag('p', $str('cmnoimprovements'), ['class' => 'text-muted']);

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
    echo $table->data ? html_writer::table($table) : html_writer::tag('p', $str('appealsnone'), ['class' => 'text-muted']);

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
    echo $table->data ? html_writer::table($table) : html_writer::tag('p', $str('cmnolearners'), ['class' => 'text-muted']);
    echo $OUTPUT->footer();
    exit;
}

// The qualification at a glance.
if (!$rows) {
    echo $OUTPUT->notification($str('cmnounits'), 'info');
    echo $OUTPUT->footer();
    exit;
}
$totals = compliance::totals($rows);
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
        . $tile($totals->competent, $str('cmtile_competent', $totals->learners)),
    'd-flex flex-wrap gap-2 mb-3 er-cm-tiles'
);

// Find a learner.
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $base->out_omit_querystring(), 'class' => 'mb-3 d-flex gap-2']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'categoryid', 'value' => $categoryid]);
echo html_writer::label($str('cmfindlearner'), 'cm-q', false, ['class' => 'visually-hidden']);
echo html_writer::empty_tag('input', ['type' => 'search', 'name' => 'q', 'id' => 'cm-q', 'value' => $search,
    'class' => 'form-control w-auto', 'placeholder' => $str('cmfindlearner')]);
echo html_writer::tag('button', get_string('search'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
echo html_writer::end_tag('form');
if ($search !== '') {
    $found = compliance::find_learners($categoryid, $search);
    $items = array_map(fn($u) => html_writer::link(new moodle_url($base, ['userid' => $u->id]), fullname($u))
        . ' <span class="text-muted small">' . s($u->email) . '</span>', array_slice($found, 0, 30, true));
    echo $items ? html_writer::alist($items) : html_writer::tag('p', $str('cmnomatch'), ['class' => 'text-muted']);
}

// Filter by light.
$filters = ['' => $str('cmshow_all'), 'red' => $str('cmshow_red'), 'amber' => $str('cmshow_amber')];
echo html_writer::div(implode(' ', array_map(
    fn($key, $label) => html_writer::link(
        new moodle_url($base, $key !== '' ? ['show' => $key] : []),
        $label,
        ['class' => 'btn btn-sm ' . ($show === $key ? 'btn-primary' : 'btn-outline-secondary')]
    ),
    array_keys($filters),
    $filters
)), 'mb-2');

$table = new html_table();
$table->head = ['', $str('scheduleunit'), $str('cmcol_tools'), $str('cmcol_mapping'), $str('cmcol_validation'),
    $str('cmcol_assessors'), $str('cmcol_actions'), $str('cmcol_learners'), $str('cmcol_why')];
$table->attributes['class'] = 'generaltable er-cm-units';
$order = ['red' => 0, 'amber' => 1, 'green' => 2];
uasort($rows, fn($a, $b) => [$order[$a->level], $a->unit->label] <=> [$order[$b->level], $b->unit->label]);
foreach ($rows as $id => $row) {
    if ($show !== '' && $row->level !== $show) {
        continue;
    }
    $table->data[] = [
        $badge($row->level),
        html_writer::link(new moodle_url($base, ['unitid' => $id]), s($row->unit->label))
            . html_writer::div(s(implode(', ', $row->courses)), 'small text-muted'),
        $str('cmcell_tools', (object) ['reviewed' => $row->tools - $row->toolsnotreviewed, 'tools' => $row->tools]),
        $row->gaps ? $str('cmreason_gaps', $row->gaps) : '✓',
        s($str('schedulestatus_' . $row->status)) . ($row->due ? html_writer::div(
            s($str('cmvalue_due', dates::date($row->due))),
            'small text-muted'
        ) : ''),
        $row->credentialissues ? $str('cmreason_credentials', $row->credentialissues) : count($row->assessors),
        count($row->improvements) . ($row->overdueactions ? ' (' . $str('cmoverduen', $row->overdueactions) . ')' : ''),
        $str('cmcell_learners', (object) ['competent' => $row->competent, 'learners' => count($row->learners)]),
        html_writer::tag('small', s(implode('; ', $row->reasons))),
    ];
}
echo html_writer::table($table);
echo $OUTPUT->footer();
