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
 * The workplace supervisor's page, reached from the link emailed to them, with no Moodle account: one learner's
 * placement hours to confirm or query, a report on the learner, their name and a declaration. Nothing else on the site
 * is reachable from here.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// The supervisor has no account: no require_login() on purpose. Access is by the link's token alone, for one placement.
// phpcs:ignore moodle.Files.RequireLogin.Missing
require_once(__DIR__ . '/../../config.php');

use report_evidencereporter\local\branding;
use report_evidencereporter\local\dates;
use report_evidencereporter\local\placements;
use report_evidencereporter\local\terms;

$token = optional_param('t', '', PARAM_ALPHANUM);
$str = fn($key, $a = null) => terms::str($key, $a);

// The token is never put in the page's URL, so it doesn't end up in logs or links from the page.
$PAGE->set_url(new moodle_url('/report/evidencereporter/supervisor.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('popup');
$PAGE->set_title($str('supertitle'));
$PAGE->set_cacheable(false);

$placement = placements::from_token($token);
if (!$placement) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('supertitle'));
    echo $OUTPUT->notification($str('superlinkinvalid'), 'warning', false);
    echo $OUTPUT->footer();
    exit;
}
placements::opened((int) $placement->id);

$learner = core_user::get_user($placement->userid, '*', MUST_EXIST);
$course = get_course($placement->courseid);
$coursename = format_string($course->fullname, true, ['context' => context_course::instance($course->id)]);
$entries = placements::entries((int) $placement->id);
$waiting = array_filter($entries, fn($e) => (int) $e->status === placements::WAITING);

$errors = [];
$posted = (bool) data_submitted();
$signedid = 0;
$decisionin = $hoursin = $commentin = [];
if ($posted && !confirm_sesskey()) {
    $errors[] = $str('supersessionexpired');
} else if ($posted) {
    $decisions = [];
    $decisionin = optional_param_array('decision', [], PARAM_ALPHA);
    $hoursin = optional_param_array('hours', [], PARAM_RAW_TRIMMED);
    $commentin = optional_param_array('comment', [], PARAM_TEXT);
    foreach ($waiting as $entry) {
        $choice = $decisionin[$entry->id] ?? '';
        if ($choice === 'confirm') {
            $minutes = placements::parse_hours((string) ($hoursin[$entry->id] ?? placements::hours((int) $entry->minutes)));
            if ($minutes === null) {
                $errors[] = $str('superhoursinvalid', dates::date((int) $entry->entrydate));
                continue;
            }
            $decisions[$entry->id] = ['status' => placements::CONFIRMED, 'minutes' => $minutes,
                'comment' => (string) ($commentin[$entry->id] ?? '')];
        } else if ($choice === 'query') {
            if (trim((string) ($commentin[$entry->id] ?? '')) === '') {
                $errors[] = $str('superqueryneedscomment', dates::date((int) $entry->entrydate));
                continue;
            }
            $decisions[$entry->id] = ['status' => placements::QUERIED, 'minutes' => 0,
                'comment' => (string) $commentin[$entry->id]];
        }
    }
    $signedname = trim(optional_param('signedname', '', PARAM_TEXT));
    $report = trim(optional_param('report', '', PARAM_TEXT));
    if ($signedname === '') {
        $errors[] = $str('supernameneeded');
    }
    if (!optional_param('declare', 0, PARAM_BOOL)) {
        $errors[] = $str('superdeclareneeded');
    }
    if (!$decisions && $report === '' && !$errors) {
        $errors[] = $str('supernothing');
    }
    if (!$errors) {
        $signedid = placements::sign(
            $placement,
            $decisions,
            $signedname,
            $report,
            getremoteaddr(),
            (string) \core_useragent::get_user_agent_string()
        );
        $entries = placements::entries((int) $placement->id);
        $waiting = array_filter($entries, fn($e) => (int) $e->status === placements::WAITING);
    }
}

echo $OUTPUT->header();
$org = branding::get_orgname() ?: format_string($SITE->fullname);
echo html_writer::tag('p', s($org), ['class' => 'text-muted mb-1']);
echo $OUTPUT->heading($str('supertitle'));
$totals = placements::totals($placement, $entries);
$details = [
    $str('plclearner') => fullname($learner),
    $str('plcworkplace') => $placement->workplace,
    $str('plccourse') => $coursename,
    $str('plchoursconfirmed') => placements::hours($totals->confirmed)
        . ($totals->required ? ' / ' . placements::hours($totals->required) : ''),
];
$table = new html_table();
$table->attributes['class'] = 'generaltable';
foreach ($details as $label => $value) {
    $table->data[] = [html_writer::tag('strong', s($label)), s($value)];
}
echo html_writer::table($table);

if ($signedid) {
    $signoff = $DB->get_record(placements::SIGNOFFS, ['id' => $signedid]);
    echo $OUTPUT->notification($str('superthanks', (object) ['entries' => $signoff->entries,
        'hours' => placements::hours((int) $signoff->confirmedminutes)]), 'success', false);
}
foreach ($errors as $error) {
    echo $OUTPUT->notification(s($error), 'error', false);
}

echo html_writer::tag('p', $str('superintro', s(fullname($learner))));
$formattrs = ['method' => 'post', 'action' => (new moodle_url('/report/evidencereporter/supervisor.php'))->out(false),
    'autocomplete' => 'off'];
echo html_writer::start_tag('form', $formattrs);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 't', 'value' => $token]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);

echo $OUTPUT->heading($str('superwaiting'), 3);
if (!$waiting) {
    echo html_writer::tag('p', $str('supernowaiting'), ['class' => 'text-muted']);
}
$keep = !$signedid && $posted;
foreach ($waiting as $entry) {
    $choice = $keep ? ($decisionin[$entry->id] ?? '') : '';
    $hours = $hoursin[$entry->id] ?? placements::hours((int) $entry->minutes);
    $comment = $keep ? ($commentin[$entry->id] ?? '') : '';
    $name = fn($field) => $field . '[' . $entry->id . ']';
    $idbase = 'er-entry-' . $entry->id;
    $body = html_writer::tag('h4', s(dates::date((int) $entry->entrydate, 'strftimedaydate')) . ' · '
        . s($str('superlogged', placements::hours((int) $entry->minutes))), ['class' => 'h6']);
    $body .= html_writer::tag('p', nl2br(s((string) $entry->activities)));
    $radio = function (string $value, string $label) use ($name, $choice, $idbase) {
        $attrs = ['type' => 'radio', 'name' => $name('decision'), 'value' => $value, 'id' => $idbase . '-' . $value,
            'class' => 'form-check-input'];
        if ($choice === $value) {
            $attrs['checked'] = 'checked';
        }
        return html_writer::div(
            html_writer::empty_tag('input', $attrs)
                . html_writer::label($label, $idbase . '-' . $value, false, ['class' => 'form-check-label']),
            'form-check form-check-inline'
        );
    };
    $body .= html_writer::div($radio('confirm', $str('superconfirm')) . $radio('query', $str('superquery'))
        . $radio('', $str('superlater')), 'mb-2');
    $body .= html_writer::div(
        html_writer::label($str('superhoursconfirmed'), $idbase . '-hours', false, ['class' => 'form-label small mb-0'])
        . html_writer::empty_tag('input', ['type' => 'text', 'name' => $name('hours'), 'value' => $hours,
            'id' => $idbase . '-hours', 'class' => 'form-control', 'style' => 'max-width: 8rem', 'inputmode' => 'decimal']),
        'mb-2'
    );
    $body .= html_writer::div(
        html_writer::label($str('supercomment'), $idbase . '-comment', false, ['class' => 'form-label small mb-0'])
        . html_writer::tag('textarea', s($comment), ['name' => $name('comment'), 'id' => $idbase . '-comment',
            'rows' => 2, 'class' => 'form-control']),
        'mb-1'
    );
    echo html_writer::div(html_writer::div($body, 'card-body'), 'card mb-3');
}

echo $OUTPUT->heading($str('superreport'), 3);
echo html_writer::tag('p', $str('superreportintro'), ['class' => 'small text-muted']);
echo html_writer::tag('textarea', $keep ? s(optional_param('report', '', PARAM_TEXT)) : '', ['name' => 'report',
    'rows' => 5, 'class' => 'form-control mb-3', 'aria-label' => $str('superreport')]);

echo $OUTPUT->heading($str('supersign'), 3);
echo html_writer::div(
    html_writer::label($str('supername'), 'er-signedname', false, ['class' => 'form-label'])
    . html_writer::empty_tag('input', ['type' => 'text', 'name' => 'signedname', 'id' => 'er-signedname',
        'class' => 'form-control', 'style' => 'max-width: 24rem', 'maxlength' => 255,
        'value' => $keep ? optional_param('signedname', '', PARAM_TEXT) : '']),
    'mb-2'
);
echo html_writer::div(
    html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'declare', 'value' => 1, 'id' => 'er-declare',
        'class' => 'form-check-input'])
    . html_writer::label($str('plcdeclarationtext'), 'er-declare', false, ['class' => 'form-check-label']),
    'form-check mb-3'
);
echo html_writer::tag('button', $str('supersubmit'), ['type' => 'submit', 'class' => 'btn btn-primary mb-4']);
echo html_writer::end_tag('form');

// What's been confirmed or queried before.
$done = array_filter($entries, fn($e) => (int) $e->status !== placements::WAITING);
if ($done) {
    echo $OUTPUT->heading($str('superdone'), 3);
    $table = new html_table();
    $table->head = [get_string('date'), $str('plchours'), get_string('status'), $str('plcsupervisorcomment')];
    $table->attributes['class'] = 'generaltable';
    foreach ($done as $entry) {
        $table->data[] = [s(dates::date((int) $entry->entrydate)), s(placements::entry_hours($entry)),
            s(placements::status_text($entry)), nl2br(s((string) $entry->supervisorcomment))];
    }
    echo html_writer::table($table);
}
echo html_writer::tag('p', $str('superprivacy', s($org)), ['class' => 'small text-muted']);
echo $OUTPUT->footer();
