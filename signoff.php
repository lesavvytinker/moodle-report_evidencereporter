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
 * Sign off units: learners down the side, the course's units across; tick units that are ready and rate them all
 * Competent in one go.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use report_evidencereporter\local\signoff;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$courseid = required_param('courseid', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

$course = get_course($courseid);
require_login($course, false);
terms::use_course((int) $course->id);
$context = context_course::instance($course->id);
if (!signoff::can_sign_off($context)) {
    require_capability('moodle/competency:competencygrade', $context);
}
if (!\core_competency\api::is_enabled()) {
    throw new moodle_exception('competenciesarenotenabled', 'core_competency');
}
$url = new moodle_url('/report/evidencereporter/signoff.php', ['courseid' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('signoffunits', 'report_evidencereporter') . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));
navigation_node::override_active_url($url);
$str = fn($key, $a = null) => terms::str($key, $a);

$groupid = 0;
if (groups_get_course_groupmode($course)) {
    $groupid = (int) groups_get_course_group($course, true);
}
$any = has_capability(signoff::CAPABILITY_ANY, $context);

// Add units to the course, so they can be rated there.
if ($action === 'linkunits' && confirm_sesskey()) {
    require_capability('moodle/competency:coursecompetencymanage', $context);
    $added = signoff::link_units((int) $course->id, array_keys(signoff::get_unlinked_units((int) $course->id)));
    redirect($url, $str('signoffunitsadded', $added), null, \core\output\notification::NOTIFY_SUCCESS);
}

// The units chosen: posted as cell[userid][unitid]; or every ready unit.
$grid = signoff::grid((int) $course->id, $groupid);
$selected = [];
if (in_array($action, ['review', 'confirm'], true)) {
    require_sesskey();
    if (optional_param('allready', 0, PARAM_BOOL)) {
        foreach ($grid->rows as $row) {
            foreach ($row->units as $unitid => $state) {
                if ($state->ready && !isset($grid->unlinked[$unitid])) {
                    $selected[] = [(int) $row->userid, (int) $unitid];
                }
            }
        }
    } else {
        $cells = optional_param_array('cell', [], PARAM_RAW);
        foreach ($cells as $userid => $units) {
            foreach ((array) $units as $unitid => $on) {
                if ($on) {
                    $selected[] = [clean_param($userid, PARAM_INT), clean_param($unitid, PARAM_INT)];
                }
            }
        }
    }
    $note = trim(optional_param('note', '', PARAM_TEXT));
    if (!$selected) {
        redirect($url, $str('signoffnoneselected'), null, \core\output\notification::NOTIFY_WARNING);
    }
    if ($action === 'confirm') {
        $result = signoff::sign_off((int) $course->id, $selected, $note, $groupid);
        $message = $str('signoffdone', $result->done);
        if ($result->skipped) {
            $message .= ' ' . $str('signoffskipped', count($result->skipped));
        }
        redirect($url, $message, null, $result->skipped ? \core\output\notification::NOTIFY_WARNING
            : \core\output\notification::NOTIFY_SUCCESS);
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('signoffunits'));
if ($any && has_capability('moodle/competency:competencygrade', $context)) {
    echo html_writer::div($OUTPUT->single_button(
        new moodle_url('/report/evidencereporter/credittransfer.php', ['courseid' => $course->id]),
        $str('ct'),
        'get'
    ), 'mb-3');
}
if (groups_get_course_groupmode($course)) {
    echo groups_print_course_menu($course, $url, true);
}

$names = [];
foreach ($grid->rows as $row) {
    $names[(int) $row->userid] = fullname($row->user);
}

// Review before signing off.
if ($action === 'review') {
    $items = [];
    foreach ($selected as [$userid, $unitid]) {
        $items[] = s(($names[$userid] ?? '?') . ' — ' . ($grid->units[$unitid]->label ?? '?'));
    }
    echo html_writer::tag('p', $str('signoffreviewintro', count($selected)));
    echo html_writer::alist($items);
    if ($note !== '') {
        echo html_writer::tag('p', html_writer::tag('strong', $str('signoffnote')) . ': ' . s($note));
    }
    $hidden = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'confirm']) .
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'note', 'value' => $note]);
    foreach ($selected as [$userid, $unitid]) {
        $hidden .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => "cell[{$userid}][{$unitid}]", 'value' => 1]);
    }
    echo html_writer::tag(
        'form',
        $hidden .
        html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary me-2',
            'value' => $str('signoffconfirm', count($selected))]) .
        html_writer::link($url, get_string('cancel'), ['class' => 'btn btn-secondary']),
        ['method' => 'post', 'action' => $url->out(false)]
    );
    echo $OUTPUT->footer();
    die();
}

echo html_writer::tag('p', $str('signoffintro'));

// Units that can't be rated here yet.
if ($grid->unlinked) {
    $labels = array_map(fn($u) => s($u->label), $grid->unlinked);
    $message = $str('signoffunlinked') . html_writer::alist($labels);
    if (has_capability('moodle/competency:coursecompetencymanage', $context)) {
        $message .= $OUTPUT->single_button(
            new moodle_url($url, ['action' => 'linkunits', 'sesskey' => sesskey()]),
            $str('signofflinkunits'),
            'post'
        );
    } else {
        $message .= html_writer::tag('p', $str('signoffunlinkedask'));
    }
    echo $OUTPUT->notification($message, \core\output\notification::NOTIFY_WARNING);
}

$units = array_filter($grid->units, fn($unit) => !isset($grid->unlinked[$unit->id]));
if (!$units || !$grid->rows) {
    echo $OUTPUT->notification(
        $units ? $str('signoffnolearners') : $str('signoffnounits'),
        \core\output\notification::NOTIFY_INFO
    );
    echo $OUTPUT->footer();
    die();
}

// The grid.
$table = new html_table();
$table->attributes['class'] = 'generaltable er-signoff';
$table->head = [terms::get('learner')];
foreach ($units as $unit) {
    $table->head[] = s($unit->label);
}
$readytotal = 0;
foreach ($grid->rows as $row) {
    $cells = [html_writer::link(
        new moodle_url('/report/evidencereporter/print.php', ['userid' => $row->userid]),
        s($names[(int) $row->userid]),
        ['target' => '_blank']
    )];
    foreach ($units as $unitid => $unit) {
        $state = $row->units[$unitid] ?? null;
        $rateurl = new moodle_url('/admin/tool/lp/user_competency_in_course.php', ['courseid' => $course->id,
            'competencyid' => $unitid, 'userid' => $row->userid]);
        if (!$state) {
            $cells[] = '';
            continue;
        }
        if ($state->rated) {
            $cells[] = html_writer::link($rateurl, s($state->ratingtext), ['target' => '_blank',
                'class' => 'badge ' . ($state->proficient ? 'bg-success' : 'bg-danger')]);
            continue;
        }
        if (!empty($state->rpl)) {
            $cells[] = html_writer::link($state->rpl->url, $str('rplgranted'), ['target' => '_blank',
                'class' => 'badge bg-success', 'title' => $str('rplgrantedin', $state->rpl->coursename)]);
            continue;
        }
        $parts = [];
        $id = "er-so-{$row->userid}-{$unitid}";
        if ($state->ready || $any) {
            $parts[] = html_writer::empty_tag('input', ['type' => 'checkbox', 'class' => 'form-check-input me-1',
                'name' => "cell[{$row->userid}][{$unitid}]", 'value' => 1, 'id' => $id]) .
                html_writer::label(
                    $state->ready ? $str('signoffready') : $str('signoffnotready'),
                    $id,
                    false,
                    ['class' => $state->ready ? 'badge er-ready' : 'small text-muted']
                );
            $readytotal += $state->ready ? 1 : 0;
        } else if ($state->readypending) {
            $parts[] = html_writer::link(new moodle_url('/report/evidencereporter/declarations.php', ['courseid' => $course->id,
                'userid' => $row->userid]), $str('signoffwaitingdecl'), ['class' => 'badge er-readypending',
                'target' => '_blank']);
        } else if ($state->assessments) {
            $parts[] = html_writer::span($str('signoffwaiting', $state->waiting), 'small text-muted');
        } else {
            $parts[] = html_writer::span($str('signoffnoassessments'), 'small text-muted');
        }
        $parts[] = html_writer::link($rateurl, $str('signoffrate'), ['target' => '_blank', 'class' => 'small ms-2']);
        $cells[] = implode('', $parts);
    }
    $table->data[] = $cells;
}

$form = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
    html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'review']) .
    sticky_table::render($table) .
    html_writer::div(
        html_writer::label($str('signoffnote'), 'er-so-note', true, ['class' => 'form-label']) .
        html_writer::tag('textarea', '', ['name' => 'note', 'id' => 'er-so-note', 'rows' => 2, 'cols' => 70,
            'class' => 'form-control', 'placeholder' => $str('signoffnoteplaceholder')]),
        'mb-3'
    ) .
    html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary me-2',
        'value' => $str('signoffselected')]) .
    ($readytotal ? html_writer::tag('button', $str('signoffallready', $readytotal), ['type' => 'submit',
        'name' => 'allready', 'value' => 1, 'class' => 'btn btn-outline-primary']) : '');
echo html_writer::tag('form', $form, ['method' => 'post', 'action' => $url->out(false)]);
echo html_writer::tag('p', $str('signoffnyc'), ['class' => 'small text-muted mt-3']);
echo $OUTPUT->footer();
