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
 * Assessment appeals: a course's appeals (staff) or your own (learners); lodging one; one appeal with its reviewer,
 * outcome and any referral for independent review.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use report_evidencereporter\form\appeal_action_form;
use report_evidencereporter\form\appeal_form;
use report_evidencereporter\local\appeals;
use report_evidencereporter\local\dates;
use report_evidencereporter\local\marking;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$id = optional_param('id', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$appeal = $id ? appeals::get($id) : null;
if ($id && !$appeal) {
    throw new moodle_exception('invalidrecord', 'error', '', appeals::TABLE);
}
$courseid = $appeal ? (int) $appeal->courseid : required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
terms::use_course((int) $course->id);
$context = context_course::instance($course->id);
$canmanage = appeals::can_manage((int) $course->id);
if ($appeal) {
    if (!appeals::can_view($appeal)) {
        throw new required_capability_exception($context, 'report/evidencereporter:appeals', 'nopermissions', '');
    }
} else if (!$canmanage) {
    require_capability('report/evidencereporter:lodgeappeal', $context);
}

$str = fn($key, $a = null) => terms::str($key, $a);
$courseurl = new moodle_url('/report/evidencereporter/appeals.php', ['courseid' => $course->id]);
$url = $appeal ? new moodle_url('/report/evidencereporter/appeals.php', ['id' => $appeal->id]) : $courseurl;
$PAGE->set_url($action !== '' ? new moodle_url($url, ['action' => $action]) : $url);
$PAGE->set_pagelayout('report');
$PAGE->set_title($str('appeals') . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));
navigation_node::override_active_url($courseurl);

$name = function (int $userid): string {
    $user = $userid ? core_user::get_user($userid) : null;
    return $user ? fullname($user) : '';
};
$badgeclass = [appeals::LODGED => 'bg-secondary', appeals::REVIEW => 'bg-info', appeals::UPHELD => 'bg-success',
    appeals::NOTUPHELD => 'bg-dark', appeals::WITHDRAWN => 'bg-light text-dark'];
$statusbadge = function (stdClass $appeal) use ($badgeclass, $str): string {
    $html = html_writer::span(s(appeals::status_text($appeal)), 'badge ' . $badgeclass[$appeal->status]);
    if (appeals::overdue($appeal)) {
        $html .= ' ' . html_writer::span($str('appealoverdue'), 'badge bg-danger');
    }
    return $html;
};

// Lodge an appeal.
if ($action === 'lodge' && !$appeal) {
    $cms = [];
    $units = marking::get_units((int) $course->id);
    foreach (marking::get_assessments((int) $course->id, array_keys($units)) as $cmid => $assessment) {
        $cms[(int) $cmid] = $assessment->cm->get_formatted_name();
    }
    $unitnames = array_map(fn($u) => $u->label, $units);
    $learners = $canmanage ? array_map(fn($u) => fullname($u), marking::get_learners((int) $course->id)) : [];
    $form = new appeal_form(null, ['cms' => $cms, 'units' => $unitnames, 'learners' => $learners,
        'days' => appeals::due_days()]);
    $form->set_data(['courseid' => $course->id, 'cmid' => optional_param('cmid', 0, PARAM_INT)]);
    if ($form->is_cancelled()) {
        redirect($courseurl);
    }
    if ($data = $form->get_data()) {
        $learnerid = $canmanage ? (int) $data->userid : (int) $USER->id;
        $newid = appeals::lodge((int) $course->id, $learnerid, (int) $data->cmid, (int) $data->competencyid, $data->grounds);
        redirect(
            new moodle_url('/report/evidencereporter/appeals.php', ['id' => $newid]),
            $str('appeallodgedok', dates::date(time() + appeals::due_days() * DAYSECS)),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('appeallodge'));
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

if (!$appeal) {
    // The course's appeals, or your own.
    $list = appeals::for_course((int) $course->id, $canmanage ? 0 : (int) $USER->id);
    if ($canmanage) {
        $visible = marking::get_learners((int) $course->id);
        $list = array_filter($list, fn($a) => isset($visible[(int) $a->userid]));
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('appeals'));
    echo html_writer::tag('p', $str($canmanage ? 'appealsintrostaff' : 'appealsintrolearner', appeals::due_days()));
    echo html_writer::div($OUTPUT->single_button(
        new moodle_url($courseurl, ['action' => 'lodge']),
        $str($canmanage ? 'appeallodgefor' : 'appeallodge'),
        'get',
        ['primary' => true]
    ), 'mb-3');
    if (!$list) {
        echo html_writer::tag('p', $str('appealsnone'), ['class' => 'text-muted']);
    } else {
        $table = new html_table();
        $table->head = [$str('appeallodged'), $str('appeallearner'), $str('appealsubject'), $str('appealdecision'),
            get_string('status'), $str('appealreviewer'), $str('appealdue')];
        $table->attributes['class'] = 'generaltable er-appeals';
        foreach ($list as $a) {
            $table->data[] = [
                html_writer::link(
                    new moodle_url('/report/evidencereporter/appeals.php', ['id' => $a->id]),
                    s(dates::date((int) $a->timelodged))
                ),
                s($name((int) $a->userid)),
                s(appeals::subject($a)),
                s((string) $a->decision),
                $statusbadge($a),
                s($name((int) $a->reviewerid)),
                in_array($a->status, appeals::OPEN, true) ? s(dates::date((int) $a->duedate))
                    : s($str('appealdays', appeals::days_taken($a))),
            ];
        }
        echo sticky_table::render($table);
    }
    echo $OUTPUT->footer();
    exit;
}

// One appeal: actions.
$appealurl = new moodle_url('/report/evidencereporter/appeals.php', ['id' => $appeal->id]);
$islearner = (int) $appeal->userid === (int) $USER->id;
$allowed = [
    'assign' => $canmanage && in_array($appeal->status, appeals::OPEN, true),
    'decide' => appeals::can_decide($appeal),
    'withdraw' => ($canmanage || $islearner) && in_array($appeal->status, appeals::OPEN, true),
    'refer' => $canmanage && in_array($appeal->status, [appeals::UPHELD, appeals::NOTUPHELD], true),
];
if (isset($allowed[$action])) {
    if (!$allowed[$action]) {
        throw new moodle_exception('appealcantdo', 'report_evidencereporter');
    }
    $reviewers = $action === 'assign' ? appeals::possible_reviewers($appeal) : [];
    $form = new appeal_action_form(null, ['action' => $action, 'reviewers' => $reviewers]);
    $form->set_data(['id' => $appeal->id, 'reviewerid' => $appeal->reviewerid ?: '', 'duedate' => $appeal->duedate]);
    if ($form->is_cancelled()) {
        redirect($appealurl);
    }
    if ($data = $form->get_data()) {
        switch ($action) {
            case 'assign':
                appeals::assign($appeal, (int) $data->reviewerid, (int) $data->duedate);
                $done = 'appealassigned';
                break;
            case 'decide':
                appeals::decide($appeal, (bool) $data->upheld, (string) $data->outcome, (string) ($data->nextsteps ?? ''));
                $done = 'appealdecidedok';
                break;
            case 'withdraw':
                appeals::withdraw($appeal, (string) $data->note);
                $done = 'appealwithdrawn';
                break;
            default:
                appeals::refer($appeal, (string) $data->externalto, (string) ($data->externalnote ?? ''));
                $done = 'appealreferred';
        }
        redirect($appealurl, $str($done), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('appealaction_' . $action) . ': ' . s($name((int) $appeal->userid)));
    echo html_writer::tag('p', s(appeals::subject($appeal)), ['class' => 'lead']);
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

// One appeal.
echo $OUTPUT->header();
echo $OUTPUT->heading($str('appeal') . ': ' . s($name((int) $appeal->userid)));
if ($canmanage) {
    echo html_writer::div(html_writer::link($courseurl, $str('appealsback')), 'mb-2');
}
$assessor = $name((int) $appeal->assessorid);
$details = [
    $str('appealsubject') => s(appeals::subject($appeal)),
    $str('appealdecision') => s(trim($appeal->decision . ($assessor !== '' ? ', ' . $assessor : '')
        . ($appeal->timedecision ? ', ' . dates::date((int) $appeal->timedecision) : ''), ', ') ?: '-'),
    get_string('status') => $statusbadge($appeal),
    $str('appeallodged') => s(dates::date((int) $appeal->timelodged)
        . ((int) $appeal->lodgedby !== (int) $appeal->userid && $appeal->lodgedby
            ? ' (' . $str('appeallodgedfor', $name((int) $appeal->lodgedby)) . ')' : '')),
    $str('appealgrounds') => nl2br(s((string) $appeal->grounds)),
    $str('appealdue') => s(dates::date((int) $appeal->duedate)),
    $str('appealreviewer') => s($appeal->reviewerid ? $name((int) $appeal->reviewerid) . ', '
        . dates::date((int) $appeal->timeassigned) : $str('appealnoreviewer')),
];
if ($appeal->timedecided) {
    $details[$str('appealdecided')] = s(dates::date((int) $appeal->timedecided) . ', ' . $name((int) $appeal->decidedby)
        . ' · ' . $str('appealdays', appeals::days_taken($appeal)));
    $details[$str($appeal->status === appeals::WITHDRAWN ? 'appealwithdrawnote' : 'appealoutcome')]
        = nl2br(s((string) $appeal->outcome));
    if ((string) $appeal->nextsteps !== '') {
        $details[$str('appealnextsteps')] = nl2br(s((string) $appeal->nextsteps));
    }
    if ($appeal->status !== appeals::WITHDRAWN) {
        $details[$str('appealnotified')] = s($appeal->timenotified ? dates::datetime((int) $appeal->timenotified) : '-');
    }
}
if ($appeal->timeexternal) {
    $details[$str('appealexternal')] = s(dates::date((int) $appeal->timeexternal) . ': ' . $appeal->externalto
        . ((string) $appeal->externalnote !== '' ? ' · ' . $appeal->externalnote : ''));
}
$table = new html_table();
$table->attributes['class'] = 'generaltable er-appeal';
foreach ($details as $label => $value) {
    $table->data[] = [html_writer::tag('strong', s($label)), $value];
}
echo sticky_table::render($table);

if (in_array((int) $USER->id, appeals::original_assessors($appeal), true) && in_array($appeal->status, appeals::OPEN, true)) {
    echo $OUTPUT->notification($str('appealyouassessed'), 'info', false);
}
$buttons = [];
foreach ($allowed as $act => $ok) {
    if ($ok) {
        $buttons[] = $OUTPUT->single_button(
            new moodle_url($appealurl, ['action' => $act]),
            $str('appealaction_' . $act),
            'get',
            ['primary' => in_array($act, ['assign', 'decide'], true)]
        );
    }
}
if ($buttons) {
    echo html_writer::div(implode(' ', $buttons), 'd-flex gap-2 flex-wrap');
}
echo $OUTPUT->footer();
