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
 * Work placements: every learner's placement and hours in a course (staff), or your own (learners); one placement's
 * hours, the supervisor's link, sign-offs and verification.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use report_evidencereporter\form\placement_entry_form;
use report_evidencereporter\form\placement_form;
use report_evidencereporter\form\placement_verify_form;
use report_evidencereporter\local\dates;
use report_evidencereporter\local\marking;
use report_evidencereporter\local\placements;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$id = optional_param('id', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$placement = $id ? placements::get($id) : null;
if ($id && !$placement) {
    throw new moodle_exception('invalidrecord', 'error', '', placements::TABLE);
}
$courseid = $placement ? (int) $placement->courseid : required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
terms::use_course((int) $course->id);
$context = context_course::instance($course->id);
$canmanage = placements::can_manage((int) $course->id);
if (!$canmanage) {
    require_capability('report/evidencereporter:logplacement', $context);
}
if ($placement && !placements::can_view($placement)) {
    throw new required_capability_exception($context, 'report/evidencereporter:placements', 'nopermissions', '');
}

$str = fn($key, $a = null) => terms::str($key, $a);
$courseurl = new moodle_url('/report/evidencereporter/placement.php', ['courseid' => $course->id]);
$url = $placement ? new moodle_url('/report/evidencereporter/placement.php', ['id' => $placement->id]) : $courseurl;
$PAGE->set_url($action !== '' ? new moodle_url($url, ['action' => $action]) : $url);
$PAGE->set_pagelayout('report');
$PAGE->set_title($str('plctitle') . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));
navigation_node::override_active_url($courseurl);

// The learner's name.
$learnername = function (stdClass $placement): string {
    $user = core_user::get_user($placement->userid);
    return $user ? fullname($user) : '';
};

// Set up or change a placement (staff).
if ($action === 'edit') {
    require_capability('report/evidencereporter:placements', $context);
    $learners = array_map(fn($u) => fullname($u), marking::get_learners((int) $course->id));
    $form = new placement_form(null, ['editing' => (bool) $placement, 'learners' => $learners]);
    $form->set_data($placement ? placement_form::values($placement)
        : ['courseid' => $course->id, 'userid' => optional_param('userid', 0, PARAM_INT) ?: '']);
    if ($form->is_cancelled()) {
        redirect($url);
    }
    if ($data = $form->get_placement()) {
        $data->courseid = $course->id;
        $data->id = $placement->id ?? 0;
        $newid = placements::save($data);
        redirect(
            new moodle_url('/report/evidencereporter/placement.php', ['id' => $newid]),
            $str('plcsaved'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str($placement ? 'plcedit' : 'plcadd'));
    if ($placement) {
        echo html_writer::tag('p', s($learnername($placement)), ['class' => 'lead']);
    }
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

if (!$placement) {
    // The course's placements.
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('plctitle'));
    $list = placements::for_course((int) $course->id, $canmanage ? 0 : (int) $USER->id);
    if (!$canmanage) {
        if (count($list) === 1) {
            redirect(new moodle_url('/report/evidencereporter/placement.php', ['id' => array_key_first($list)]));
        }
        echo html_writer::tag('p', $str($list ? 'plcintrolearner' : 'plcnoneyet'));
    } else {
        echo html_writer::tag('p', $str('plcintro'));
        echo html_writer::div($OUTPUT->single_button(
            new moodle_url($courseurl, ['action' => 'edit']),
            $str('plcadd'),
            'get',
            ['primary' => true]
        ), 'mb-3');
        // Only learners the user may see (separate groups).
        $visible = marking::get_learners((int) $course->id);
        $list = array_filter($list, fn($p) => isset($visible[(int) $p->userid]));
    }
    if ($list) {
        $table = new html_table();
        $table->head = [$str('plclearner'), $str('plcworkplace'), $str('plcsupervisor'), $str('plcdates'),
            $str('plchoursconfirmed'), $str('plchourswaiting'), $str('plclink'), $str('plcverified')];
        $table->attributes['class'] = 'generaltable er-placements';
        foreach ($list as $p) {
            $totals = placements::totals($p);
            $progress = placements::hours($totals->confirmed)
                . ($totals->required ? ' / ' . placements::hours($totals->required) : '');
            if ($totals->percent !== null) {
                $progress .= html_writer::div(
                    html_writer::div('', 'progress-bar' . ($totals->percent >= 100 ? ' bg-success' : ''), [
                        'role' => 'progressbar',
                        'style' => 'width: ' . $totals->percent . '%',
                        'aria-valuenow' => $totals->percent,
                        'aria-valuemin' => 0,
                        'aria-valuemax' => 100,
                    ]),
                    'progress mt-1',
                    ['style' => 'height: .5rem']
                );
            }
            $queried = $str('plcqueriedcount', placements::hours($totals->queried));
            $waiting = placements::hours($totals->waiting)
                . ($totals->queried ? ' ' . html_writer::span($queried, 'badge bg-warning text-dark') : '');
            $table->data[] = [
                html_writer::link(
                    new moodle_url('/report/evidencereporter/placement.php', ['id' => $p->id]),
                    s($learnername($p))
                ),
                s($p->workplace),
                s($p->supervisorname),
                s(placements::dates_text($p)),
                $progress,
                $waiting,
                placements::link_active($p) ? html_writer::span($str('plclinkactive'), 'badge bg-info')
                    : html_writer::span($str('plclinknone'), 'badge bg-secondary'),
                $p->timeverified ? html_writer::span(dates::date((int) $p->timeverified), 'badge bg-success')
                    : html_writer::span($str('plcnotverified'), 'badge bg-light text-dark'),
            ];
        }
        echo sticky_table::render($table);
    } else if ($canmanage) {
        echo html_writer::tag('p', $str('plcnone'), ['class' => 'text-muted']);
    }
    echo $OUTPUT->footer();
    exit;
}

// One placement.
$placementurl = new moodle_url('/report/evidencereporter/placement.php', ['id' => $placement->id]);
$entries = placements::entries((int) $placement->id);

if ($action === 'delete') {
    require_capability('report/evidencereporter:placements', $context);
    if (optional_param('confirm', 0, PARAM_BOOL) && confirm_sesskey()) {
        placements::delete((int) $placement->id);
        redirect($courseurl, $str('plcdeleted'), null, \core\output\notification::NOTIFY_INFO);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        $str('plcdeleteconfirm', (object) ['learner' => $learnername($placement),
            'workplace' => $placement->workplace]),
        new moodle_url($placementurl, ['action' => 'delete', 'confirm' => 1, 'sesskey' => sesskey()]),
        $placementurl
    );
    echo $OUTPUT->footer();
    exit;
}

if ($action === 'entry') {
    if (!placements::can_log($placement)) {
        throw new required_capability_exception($context, 'report/evidencereporter:logplacement', 'nopermissions', '');
    }
    $entryid = optional_param('entry', 0, PARAM_INT);
    $entry = $entryid ? ($entries[$entryid] ?? null) : null;
    if ($entryid && (!$entry || (int) $entry->status === placements::CONFIRMED)) {
        throw new moodle_exception('plcentrylocked', 'report_evidencereporter');
    }
    $form = new placement_entry_form(null, ['editing' => (bool) $entry]);
    $form->set_data($entry ? ['id' => $placement->id, 'entry' => $entry->id, 'entrydate' => $entry->entrydate,
        'hours' => placements::hours((int) $entry->minutes), 'activities' => $entry->activities]
        : ['id' => $placement->id, 'entrydate' => time()]);
    if ($form->is_cancelled()) {
        redirect($placementurl);
    }
    if ($data = $form->get_data()) {
        $minutes = placements::parse_hours((string) $data->hours);
        if ($entry) {
            placements::update_entry((int) $entry->id, (int) $data->entrydate, $minutes, (string) $data->activities);
        } else {
            placements::add_entry((int) $placement->id, (int) $data->entrydate, $minutes, (string) $data->activities);
        }
        redirect($placementurl, $str('plcentrysaved'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str($entry ? 'plceditentry' : 'plcaddentry') . ': ' . s($placement->workplace));
    if ($entry && (int) $entry->status === placements::QUERIED) {
        echo $OUTPUT->notification($str('plcqueriedby', s((string) $entry->supervisorcomment)), 'warning', false);
    }
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

if ($action === 'deleteentry' && confirm_sesskey()) {
    if (!placements::can_log($placement)) {
        throw new required_capability_exception($context, 'report/evidencereporter:logplacement', 'nopermissions', '');
    }
    $entryid = required_param('entry', PARAM_INT);
    if (!isset($entries[$entryid])) {
        throw new moodle_exception('invalidrecord', 'error', '', placements::ENTRIES);
    }
    placements::delete_entry($entryid);
    redirect($placementurl, $str('plcentrydeleted'), null, \core\output\notification::NOTIFY_INFO);
}

if (in_array($action, ['sendlink', 'copylink', 'revoke'], true)) {
    require_capability('report/evidencereporter:placements', $context);
    require_sesskey();
    if ($action === 'sendlink') {
        $sent = placements::send_link($placement);
        redirect(
            $placementurl,
            $str($sent ? 'plclinksent' : 'plclinknotsent', s($placement->supervisoremail)),
            null,
            $sent ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_ERROR
        );
    }
    if ($action === 'revoke') {
        placements::revoke_link((int) $placement->id);
        redirect($placementurl, $str('plclinkrevoked'), null, \core\output\notification::NOTIFY_INFO);
    }
    // Copy: shown once, here only.
    $link = placements::make_link($placement, 'copied');
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('plccopylink'));
    echo $OUTPUT->notification($str('plccopylinkwarning', s($placement->supervisoremail)), 'warning', false);
    echo html_writer::empty_tag('input', ['type' => 'text', 'readonly' => 'readonly', 'class' => 'form-control mb-3',
        'value' => $link->out(false), 'onclick' => 'this.select();', 'aria-label' => $str('plccopylink')]);
    echo $OUTPUT->single_button($placementurl, get_string('continue'), 'get');
    echo $OUTPUT->footer();
    exit;
}

if ($action === 'verify') {
    require_capability('report/evidencereporter:placements', $context);
    $form = new placement_verify_form(null);
    $form->set_data(['id' => $placement->id, 'verifynote' => $placement->verifynote]);
    if ($form->is_cancelled()) {
        redirect($placementurl);
    }
    if ($data = $form->get_data()) {
        placements::verify((int) $placement->id, (string) $data->verifynote);
        redirect($placementurl, $str('plcverifiedsaved'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('plcverify') . ': ' . s($learnername($placement)));
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

// The placement.
$totals = placements::totals($placement, $entries);
$canlog = placements::can_log($placement);
echo $OUTPUT->header();
echo $OUTPUT->heading(s($learnername($placement)) . ': ' . s($placement->workplace));
if ($canmanage) {
    echo html_writer::div(html_writer::link($courseurl, $str('plcback')), 'mb-2');
}

// Details.
$details = [
    $str('plcworkplace') => s($placement->workplace),
    $str('plcsupervisor') => s(trim($placement->supervisorname
        . ($placement->supervisorrole ? ', ' . $placement->supervisorrole : ''))),
    $str('plcdates') => s(placements::dates_text($placement)),
];
if ($canmanage) {
    $details[$str('plcsupervisoremail')] = s($placement->supervisoremail)
        . ($placement->supervisorphone ? ' · ' . s($placement->supervisorphone) : '');
    if ((string) $placement->notes !== '') {
        $details[$str('plcnotes')] = nl2br(s($placement->notes));
    }
}
$details[$str('plchoursrequired')] = $totals->required ? s(placements::hours($totals->required)) : '-';
$details[$str('plchoursconfirmed')] = s(placements::hours($totals->confirmed))
    . ($totals->percent !== null ? ' (' . $totals->percent . '%)' : '');
$details[$str('plchourswaiting')] = s(placements::hours($totals->waiting))
    . ($totals->queried ? ' · ' . s($str('plcqueriedcount', placements::hours($totals->queried))) : '');
$details[$str('plcverified')] = $placement->timeverified
    ? s(dates::date((int) $placement->timeverified) . ', '
        . (($by = core_user::get_user($placement->verifiedby)) ? fullname($by) : '')
        . ((string) $placement->verifynote !== '' ? ': ' . $placement->verifynote : ''))
    : s($str('plcnotverified'));
$table = new html_table();
$table->attributes['class'] = 'generaltable er-placement-details';
foreach ($details as $label => $value) {
    $table->data[] = [html_writer::tag('strong', s($label)), $value];
}
echo sticky_table::render($table);

// Staff actions.
if ($canmanage) {
    $linkstate = placements::link_active($placement)
        ? $str('plclinkstate', (object) [
            'made' => dates::datetime((int) $placement->tokensent),
            'how' => $str($placement->tokenhow === 'copied' ? 'plclinkcopied' : 'plclinkemailed'),
            'until' => dates::date((int) $placement->tokenexpires),
            'opened' => $placement->lastopened ? dates::datetime((int) $placement->lastopened) : $str('plcnotopened'),
        ])
        : $str('plclinknonedesc');
    echo $OUTPUT->box(html_writer::tag('p', s($linkstate)), 'generalbox');
    $buttons = [
        $OUTPUT->single_button(
            new moodle_url($placementurl, ['action' => 'sendlink', 'sesskey' => sesskey()]),
            $str(placements::link_active($placement) ? 'plcresendlink' : 'plcsendlink'),
            'post',
            ['primary' => true]
        ),
        $OUTPUT->single_button(
            new moodle_url($placementurl, ['action' => 'copylink', 'sesskey' => sesskey()]),
            $str('plccopylink'),
            'post'
        ),
    ];
    if (placements::link_active($placement)) {
        $buttons[] = $OUTPUT->single_button(
            new moodle_url($placementurl, ['action' => 'revoke', 'sesskey' => sesskey()]),
            $str('plcrevoke'),
            'post'
        );
    }
    $buttons[] = $OUTPUT->single_button(new moodle_url($placementurl, ['action' => 'verify']), $str('plcverify'), 'get');
    $buttons[] = $OUTPUT->single_button(new moodle_url($placementurl, ['action' => 'edit']), $str('plcedit'), 'get');
    $buttons[] = $OUTPUT->single_button(new moodle_url($placementurl, ['action' => 'delete']), get_string('delete'), 'get');
    echo html_writer::div(implode(' ', $buttons), 'mb-4 d-flex gap-2 flex-wrap');
}

// Hours.
echo $OUTPUT->heading($str('plcentries'), 3);
if ($canlog) {
    echo html_writer::div($OUTPUT->single_button(
        new moodle_url($placementurl, ['action' => 'entry']),
        $str('plcaddentry'),
        'get',
        ['primary' => !$canmanage]
    ), 'mb-2');
}
if (!$entries) {
    echo html_writer::tag('p', $str('plcnoentries'), ['class' => 'text-muted']);
} else {
    $table = new html_table();
    $table->head = [get_string('date'), $str('plchours'), $str('plcactivities'), get_string('status'),
        $str('plcsupervisorcomment'), ''];
    $table->attributes['class'] = 'generaltable er-placement-entries';
    $badges = [placements::WAITING => 'bg-secondary', placements::CONFIRMED => 'bg-success',
        placements::QUERIED => 'bg-warning text-dark'];
    foreach ($entries as $entry) {
        $actions = '';
        if ($canlog && (int) $entry->status !== placements::CONFIRMED) {
            $editurl = new moodle_url($placementurl, ['action' => 'entry', 'entry' => $entry->id]);
            $deleteurl = new moodle_url($placementurl, ['action' => 'deleteentry', 'entry' => $entry->id,
                'sesskey' => sesskey()]);
            $actions = html_writer::link($editurl, get_string('edit')) . ' · '
                . html_writer::link($deleteurl, get_string('delete'));
        }
        $table->data[] = [
            s(dates::date((int) $entry->entrydate)),
            s(placements::entry_hours($entry)),
            nl2br(s((string) $entry->activities)),
            html_writer::span(s(placements::status_text($entry)), 'badge ' . ($badges[(int) $entry->status] ?? 'bg-secondary')),
            nl2br(s((string) $entry->supervisorcomment)),
            $actions,
        ];
    }
    $table->data[] = [
        html_writer::tag('strong', $str('plctotal')),
        html_writer::tag('strong', s(placements::hours($totals->logged))),
        '', '', '', '',
    ];
    echo sticky_table::render($table);
}

// Sign-offs.
$signoffs = placements::signoffs((int) $placement->id);
echo $OUTPUT->heading($str('plcsignoffs'), 3);
if (!$signoffs) {
    echo html_writer::tag('p', $str('plcnosignoffs'), ['class' => 'text-muted']);
} else {
    $table = new html_table();
    $table->head = [$str('plcsignedon'), $str('plcsignedby'), $str('plcsignedentries'), $str('plcreport'),
        $str('plcfingerprint')];
    $table->attributes['class'] = 'generaltable er-placement-signoffs';
    foreach ($signoffs as $signoff) {
        $intact = placements::signoff_intact($placement, $signoff);
        $table->data[] = [
            s(dates::datetime((int) $signoff->timesigned)),
            s($signoff->signedname) . ($canmanage
                ? html_writer::div(s($signoff->supervisoremail . ' · ' . $signoff->ip), 'small text-muted') : ''),
            s($str('plcsignedsummary', (object) ['entries' => $signoff->entries,
                'hours' => placements::hours((int) $signoff->confirmedminutes)])),
            nl2br(s((string) $signoff->comment)),
            html_writer::span($str($intact ? 'plcintact' : 'plcchanged'), 'badge ' . ($intact ? 'bg-success' : 'bg-danger')),
        ];
    }
    echo sticky_table::render($table);
}
echo $OUTPUT->footer();
