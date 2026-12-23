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
 * Observe learners on a checklist: tap to mark a group or one learner on one occasion, saved as you go, without
 * changing the Checklist plugin. The checklist's own marks, grade and completion are kept up to date.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use report_evidencereporter\local\checklist_items;
use report_evidencereporter\local\marking;
use report_evidencereporter\local\observations;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$sessionid = optional_param('session', 0, PARAM_INT);
$session = $sessionid ? observations::get_session($sessionid) : null;
$cmid = $session ? (int) $session->cmid : required_param('cmid', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'checklist');
require_login($course, false, $cm);
terms::use_course((int) $course->id);
observations::require_observe($cm);
$context = context_module::instance($cm->id);
$str = fn($key, $a = null) => terms::str($key, $a);

$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_secondary_active_tab('modulepage');
$PAGE->set_title($str('obstitle') . ': ' . $cm->get_formatted_name());
$cmurl = new moodle_url('/report/evidencereporter/observe.php', ['cmid' => $cmid]);

if (!$session) {
    $start = optional_param('start', '', PARAM_ALPHA);
    $PAGE->set_url($start ? new moodle_url($cmurl, ['start' => $start]) : $cmurl);
    $learners = marking::get_learners((int) $course->id);
    if ($start === 'group' || $start === 'learner') {
        // Start a session.
        $groups = observations::group_options($cm);
        $observers = [];
        foreach (get_enrolled_users($context, 'mod/checklist:updateother', 0, 'u.*', 'u.lastname, u.firstname') as $user) {
            $observers[(int) $user->id] = fullname($user);
        }
        $observers[(int) $USER->id] = fullname($USER);
        $form = new \report_evidencereporter\form\observe_session_form(null, ['mode' => $start,
            'learners' => array_map(fn($u) => fullname($u), $learners), 'groups' => $groups,
            'observers' => $observers]);
        $active = (int) groups_get_activity_group($cm, true);
        $form->set_data(['cmid' => $cmid, 'start' => $start, 'observedate' => time(), 'observerid' => $USER->id,
            'groupid' => isset($groups[$active]) ? $active : array_key_first($groups ?: [0 => '']),
            'userid' => optional_param('userid', 0, PARAM_INT) ?: '']);
        if ($form->is_cancelled()) {
            redirect($cmurl);
        }
        if ($data = $form->get_data()) {
            $groupid = (int) ($data->groupid ?? 0);
            if ($start === 'group' && !isset($groups[$groupid])) {
                throw new moodle_exception('nopermissions', 'error', '', 'group');
            }
            $id = observations::create_session(
                $cm,
                $start === 'group' ? $groupid : 0,
                $start === 'learner' ? (int) $data->userid : 0,
                (int) $data->observedate,
                (string) $data->setting,
                isset($observers[(int) $data->observerid]) ? (int) $data->observerid : (int) $USER->id
            );
            redirect(new moodle_url('/report/evidencereporter/observe.php', ['session' => $id]));
        }
        echo $OUTPUT->header();
        echo $OUTPUT->heading($str($start === 'group' ? 'obsstartgroup' : 'obsstartlearner') . ': ' . $cm->get_formatted_name());
        $form->display();
        echo $OUTPUT->footer();
        exit;
    }

    // The checklist's sessions and each learner's progress.
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('obstitle') . ': ' . $cm->get_formatted_name());
    echo html_writer::tag('p', $str('obsintro'));
    echo html_writer::div(
        $OUTPUT->single_button(new moodle_url($cmurl, ['start' => 'group']), $str('obsstartgroup'), 'get', ['primary' => true])
            . ' ' . $OUTPUT->single_button(new moodle_url($cmurl, ['start' => 'learner']), $str('obsstartlearner'), 'get'),
        'mb-3 d-flex gap-2 flex-wrap'
    );
    $sessions = observations::sessions($cmid);
    echo $OUTPUT->heading($str('obssessions'), 3);
    if (!$sessions) {
        echo html_writer::tag('p', $str('obsnosessions'), ['class' => 'text-muted']);
    } else {
        $table = new html_table();
        $table->head = [get_string('date'), $str('obssetting'), $str('obswho'), $str('obsobserver'), get_string('status')];
        $table->attributes['class'] = 'generaltable er-obs-sessions';
        foreach ($sessions as $s) {
            $observer = $s->observerid ? core_user::get_user($s->observerid) : null;
            $table->data[] = [
                html_writer::link(
                    new moodle_url('/report/evidencereporter/observe.php', ['session' => $s->id]),
                    userdate($s->observedate, get_string('strftimedate', 'langconfig'))
                ),
                s($s->setting),
                s(observations::session_who($s)),
                $observer ? s(fullname($observer)) : '',
                (int) $s->status === observations::STATUS_FINISHED ? $str('obsfinished') : $str('obsinprogress'),
            ];
        }
        echo sticky_table::render($table);
    }
    // Each learner: how many items are Yes, and when they were last observed.
    $items = array_filter(observations::items($cmid), fn($i) => !$i->isheading);
    $current = observations::checklist_marks($cmid, array_keys($learners));
    $required = array_filter($items, fn($i) => !$i->optional);
    echo $OUTPUT->heading($str('obsprogress'), 3);
    $table = new html_table();
    $table->head = [get_string('fullnameuser'), $str('obsitemsseen'), $str('obslastobserved'), ''];
    $table->attributes['class'] = 'generaltable er-obs-progress';
    foreach ($learners as $userid => $learner) {
        $yes = count(array_filter($required, fn($i) => ($current[$userid][$i->id] ?? 0) === checklist_items::MARK_YES));
        $occasions = observations::occasions($cmid, (int) $userid);
        $last = $occasions ? end($occasions)->date : '';
        $table->data[] = [
            s(fullname($learner)),
            $str('obsitemscount', (object) ['yes' => $yes, 'total' => count($required)])
                . ($yes >= count($required) && $required ? ' ' . html_writer::span($str('obscomplete'), 'badge bg-success') : ''),
            s($last),
            html_writer::link(new moodle_url($cmurl, ['start' => 'learner', 'userid' => $userid]), $str('obsobservelearner')),
        ];
    }
    echo sticky_table::render($table);
    echo $OUTPUT->footer();
    exit;
}

// A session: finish, reopen or discard it.
observations::require_session($session, $cm);
$action = optional_param('action', '', PARAM_ALPHA);
$sessionurl = new moodle_url('/report/evidencereporter/observe.php', ['session' => $session->id]);
if ($action && confirm_sesskey()) {
    if ($action === 'finish') {
        if (!optional_param('declare', 0, PARAM_BOOL)) {
            redirect($sessionurl, $str('obsdeclarerequired'), null, \core\output\notification::NOTIFY_ERROR);
        }
        observations::finish($session);
        redirect($cmurl, $str('obsfinisheddone'), null, \core\output\notification::NOTIFY_SUCCESS);
    } else if ($action === 'reopen') {
        observations::reopen($session);
        redirect($sessionurl);
    } else if ($action === 'discard') {
        observations::discard($session);
        redirect($cmurl);
    }
}

$learners = observations::learners((int) $session->id);
$focus = optional_param('userid', 0, PARAM_INT) ?: (int) $session->userid;
if ($focus && !isset($learners[$focus])) {
    $focus = 0;
}
$PAGE->set_url($focus && !$session->userid ? new moodle_url($sessionurl, ['userid' => $focus]) : $sessionurl);
$PAGE->add_body_class('er-observe-page');
$open = (int) $session->status === observations::STATUS_OPEN;
$items = observations::items($cmid);
$marks = observations::marks((int) $session->id);
$checklistmarks = observations::checklist_marks($cmid, array_keys($learners));
$cell = function (int $userid, int $itemid) use ($marks, $checklistmarks): array {
    $row = $marks[$userid][$itemid] ?? null;
    $mark = $row ? (int) $row->mark : 0;
    return ['userid' => $userid, 'itemid' => $itemid, 'mark' => $mark, 'comment' => $row ? (string) $row->comment : '',
        'hascomment' => $row && trim((string) $row->comment) !== '', 'checklist' => $checklistmarks[$userid][$itemid] ?? 0,
        'yes' => $mark === checklist_items::MARK_YES, 'no' => $mark === checklist_items::MARK_NO,
        'earlier' => $mark === 0 && ($checklistmarks[$userid][$itemid] ?? 0) === checklist_items::MARK_YES];
};

// Items under their headings.
$sections = [];
$section = null;
foreach ($items as $item) {
    if ($item->isheading) {
        if ($section) {
            $sections[] = $section;
        }
        $section = ['heading' => $item->text, 'items' => []];
        continue;
    }
    $section = $section ?? ['heading' => '', 'items' => []];
    // Items often start with their own number ("1. Recognises..."): show it once.
    $label = preg_replace('/^\s*' . $item->number . '\s*[.):-]\s*/u', '', $item->text);
    $section['items'][] = ['id' => $item->id, 'number' => $item->number, 'text' => $label !== '' ? $label : $item->text,
        'optional' => $item->optional, 'disabled' => $item->disabled, 'competencies' => $item->competencies,
        'hascompetencies' => (bool) $item->competencies];
}
if ($section) {
    $sections[] = $section;
}
foreach ($sections as $i => $s) {
    $sections[$i]['colspan'] = count($s['items']);
    $sections[$i]['hasitems'] = (bool) $s['items'];
}
// The headings row only when the checklist has headings.
$hasheadings = (bool) array_filter($sections, fn($s) => $s['heading'] !== '' && $s['items']);
$observer = $session->observerid ? core_user::get_user($session->observerid) : null;
$data = [
    'sessionid' => (int) $session->id,
    'cmname' => $cm->get_formatted_name(),
    'date' => userdate($session->observedate, get_string('strftimedate', 'langconfig')),
    'setting' => (string) $session->setting,
    'who' => observations::session_who($session),
    'observer' => $observer ? fullname($observer) : '',
    'open' => $open,
    'finished' => !$open,
    'finishedon' => $session->timefinished ? userdate($session->timefinished) : '',
    'sections' => $sections,
    'hasheadings' => $hasheadings,
    'learnerrowspan' => $hasheadings ? 2 : 1,
    'backurl' => $cmurl->out(false),
    'sessionurl' => $sessionurl->out(false),
    'sesskey' => sesskey(),
    'candiscard' => $open && !$marks && !array_filter($learners, fn($l) => $l->comment !== ''),
    'checklisturl' => (new moodle_url('/mod/checklist/report.php', ['id' => $cmid]))->out(false),
];
if ($focus) {
    // One learner: big buttons, a comment on each item and the overall comment.
    $learner = $learners[$focus];
    $data['single'] = true;
    $data['learner'] = ['userid' => $focus, 'name' => fullname($learner->user), 'absent' => $learner->absent,
        'comment' => $learner->comment];
    foreach ($data['sections'] as $i => $s) {
        foreach ($s['items'] as $j => $item) {
            $data['sections'][$i]['items'][$j]['cell'] = $cell($focus, $item['id']);
        }
    }
    if (!$session->userid) {
        $ids = array_keys($learners);
        $pos = array_search($focus, $ids);
        $link = fn($userid) => (new moodle_url($sessionurl, ['userid' => $userid]))->out(false);
        $data['groupurl'] = $sessionurl->out(false);
        $data['prevurl'] = $pos > 0 ? $link($ids[$pos - 1]) : null;
        $data['nexturl'] = $pos < count($ids) - 1 ? $link($ids[$pos + 1]) : null;
    }
} else {
    // A group: learners down the side, items down the side, or one item at a time (phones). The choice is remembered.
    $layouts = ['learners', 'items', 'item'];
    $layout = optional_param('layout', '', PARAM_ALPHA);
    if (in_array($layout, $layouts) && !optional_param('auto', 0, PARAM_BOOL)) {
        set_user_preference(observations::PREFERENCE, $layout);
    }
    $saved = get_user_preferences(observations::PREFERENCE, '');
    $layout = in_array($layout, $layouts) ? $layout : (in_array($saved, $layouts) ? $saved : 'learners');
    $data['haslayouts'] = true;
    $data['layoutauto'] = $saved === '' && !optional_param('layout', '', PARAM_ALPHA);
    $data['layouts'] = array_map(fn($key) => ['key' => $key, 'label' => $str('obslayout_' . $key),
        'active' => $key === $layout,
        'url' => (new moodle_url($sessionurl, ['layout' => $key]))->out(false)], $layouts);
    $learnerdata = function (int $userid, stdClass $learner) use ($sessionurl): array {
        return ['userid' => $userid, 'name' => fullname($learner->user), 'absent' => $learner->absent,
            'comment' => $learner->comment, 'hascomment' => $learner->comment !== '',
            'url' => (new moodle_url($sessionurl, ['userid' => $userid]))->out(false)];
    };
    $data['hasrows'] = (bool) $learners;
    if ($layout === 'learners') {
        $data['grid'] = true;
        $rows = [];
        foreach ($learners as $userid => $learner) {
            $cells = [];
            foreach ($sections as $s) {
                foreach ($s['items'] as $item) {
                    $cells[] = $cell($userid, $item['id']) + ['disabled' => $item['disabled'], 'itemtext' => $item['text'],
                        'learner' => fullname($learner->user)];
                }
            }
            $rows[] = $learnerdata($userid, $learner) + ['cells' => $cells];
        }
        $data['rows'] = $rows;
    } else if ($layout === 'items') {
        // Items down the side, learners across the top.
        $data['transposed'] = true;
        $data['learnercols'] = [];
        foreach ($learners as $userid => $learner) {
            $data['learnercols'][] = $learnerdata($userid, $learner);
        }
        $data['itemrows'] = [];
        foreach ($sections as $s) {
            $rows = [];
            foreach ($s['items'] as $item) {
                $cells = [];
                foreach ($learners as $userid => $learner) {
                    $cells[] = $cell($userid, $item['id']) + ['disabled' => $item['disabled'], 'itemtext' => $item['text'],
                        'learner' => fullname($learner->user), 'absent' => $learner->absent];
                }
                $rows[] = $item + ['cells' => $cells];
            }
            $data['itemrows'][] = ['heading' => $s['heading'], 'hasheading' => $s['heading'] !== '' && $rows,
                'colspan' => count($learners) + 1, 'items' => $rows];
        }
    } else {
        // One item at a time, every learner under it: made for phones.
        $data['byitem'] = true;
        $flat = [];
        foreach ($sections as $s) {
            foreach ($s['items'] as $item) {
                $flat[$item['id']] = $item + ['heading' => $s['heading']];
            }
        }
        $ids = array_keys($flat);
        $itemid = optional_param('item', 0, PARAM_INT);
        $itemid = isset($flat[$itemid]) ? $itemid : (int) reset($ids);
        if ($itemid) {
            $pos = array_search($itemid, $ids);
            $itemurl = fn($id) => (new moodle_url($sessionurl, ['layout' => 'item', 'auto' => 1, 'item' => $id]))->out(false);
            $data['currentitem'] = $flat[$itemid] + [
                'prevurl' => $pos > 0 ? $itemurl($ids[$pos - 1]) : null,
                'nexturl' => $pos < count($ids) - 1 ? $itemurl($ids[$pos + 1]) : null,
                'position' => $str('obsitemof', (object) ['n' => $pos + 1, 'total' => count($ids)]),
            ];
            $data['itemoptions'] = array_map(fn($i) => ['id' => $i['id'], 'label' => $i['number'] . '. '
                . shorten_text($i['text'], 60), 'selected' => $i['id'] === $itemid], array_values($flat));
            $data['itemformurl'] = $sessionurl->out_omit_querystring();
            $data['learnerlist'] = [];
            foreach ($learners as $userid => $learner) {
                $data['learnerlist'][] = $learnerdata($userid, $learner) + ['cell' => $cell($userid, $itemid),
                    'itemid' => $itemid, 'disabled' => $flat[$itemid]['disabled']];
            }
        }
    }
}

$config = [
    'url' => (new moodle_url('/report/evidencereporter/observe_ajax.php'))->out(false),
    'sesskey' => sesskey(),
    'session' => (int) $session->id,
    'layoutauto' => !empty($data['layoutauto']),
    'itemurl' => (new moodle_url($sessionurl, ['layout' => 'item', 'auto' => 1]))->out(false),
    'strings' => [
        'yes' => get_string('yes'), 'no' => get_string('no'), 'none' => $str('obsnotmarked'),
        'earlier' => $str('obsseenearlier'), 'failed' => $str('obssavefailed'), 'saved' => $str('obssaved'),
        'commentfor' => $str('obscommentfor'), 'overallfor' => $str('obsoverallfor'),
    ],
];
$data['config'] = json_encode($config);
$data['lbl'] = terms::labels(['obsgridhelp', 'obslearners', 'obsopenlearner', 'obsnolearners', 'obsoverallplaceholder',
    'obsdeclaration', 'obsmarkallforlearner']);
$PAGE->requires->js(new moodle_url('/report/evidencereporter/observe.js'));

echo $OUTPUT->header();
if (!array_filter($items, fn($i) => !$i->isheading)) {
    echo $OUTPUT->notification($str('obsnoitems'), \core\output\notification::NOTIFY_INFO);
}
echo $OUTPUT->render_from_template('report_evidencereporter/observe', $data);
echo $OUTPUT->footer();
