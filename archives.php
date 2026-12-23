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
 * Course archives: every learner's evidence packs, kept at site level after a course ends or is deleted. List, make one
 * now, open one, download it whole or one learner's file, and delete one past its keep-until date.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use report_evidencereporter\local\archives;
use report_evidencereporter\local\dates;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$id = optional_param('id', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$search = optional_param('search', '', PARAM_TEXT);

admin_externalpage_setup('report_evidencereporter_archives');
$context = context_system::instance();
require_capability(archives::CAPABILITY, $context);
$str = fn($key, $a = null) => terms::str($key, $a);
$baseurl = new moodle_url('/report/evidencereporter/archives.php');

// Make an archive of a course now.
if ($action === 'make' && confirm_sesskey()) {
    $courseid = required_param('courseid', PARAM_INT);
    if ($courseid && $courseid != SITEID && $DB->record_exists('course', ['id' => $courseid])) {
        if (archives::queue($courseid, (int) $USER->id)) {
            redirect($baseurl, $str('archivequeued'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
        redirect($baseurl, $str('archivealready'), null, \core\output\notification::NOTIFY_INFO);
    }
    redirect($baseurl);
}

$archive = $id ? archives::get($id) : null;
if ($id && !$archive) {
    throw new moodle_exception('invalidrecord', 'error', '', archives::TABLE);
}

// Try an unfinished archive again; prepare a download of a whole archive (both in the background).
if ($archive && in_array($action, ['retry', 'download'], true) && confirm_sesskey()) {
    $queued = $action === 'retry' ? archives::retry((int) $archive->id, (int) $USER->id)
        : archives::queue_download((int) $archive->id, (int) $USER->id);
    redirect(
        new moodle_url($baseurl, ['id' => $archive->id]),
        $str($queued ? ($action === 'retry' ? 'archivequeued' : 'archivedownloadqueued') : 'archivequeuefailed'),
        null,
        $queued ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_INFO
    );
}

// Make new archives of the courses whose archives are missing their group assignments' work.
if ($action === 'remake' && confirm_sesskey()) {
    $count = archives::remake((int) $USER->id);
    redirect($baseurl, $str('archivesremade', $count), null, \core\output\notification::NOTIFY_SUCCESS);
}

// Download one learner's file.
if ($archive && $action === 'file' && confirm_sesskey()) {
    $name = required_param('file', PARAM_FILE);
    $file = archives::files((int) $archive->id)[$name] ?? null;
    if (!$file) {
        throw new moodle_exception('filenotfound', 'error');
    }
    send_stored_file($file, 0, 0, true);
}
if ($archive && $action === 'delete') {
    if ((int) $archive->keepuntil > time()) {
        throw new moodle_exception('archivekeep', 'report_evidencereporter', '', dates::date((int) $archive->keepuntil));
    }
    if (optional_param('confirm', 0, PARAM_BOOL) && confirm_sesskey()) {
        archives::delete((int) $archive->id);
        redirect($baseurl, $str('archivedeleted'), null, \core\output\notification::NOTIFY_INFO);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        $str('archivedeleteconfirm', s($archive->coursename)),
        new moodle_url($baseurl, ['id' => $archive->id, 'action' => 'delete', 'confirm' => 1, 'sesskey' => sesskey()]),
        new moodle_url($baseurl, ['id' => $archive->id])
    );
    echo $OUTPUT->footer();
    exit;
}

// An archive's status, with how far it's got while it's being made.
$status = function (stdClass $a) use ($str): string {
    $colour = [archives::COMPLETE => 'bg-success text-white', archives::INCOMPLETE => 'bg-danger text-white',
        archives::BUILDING => 'bg-secondary text-dark'];
    $badge = html_writer::span($str('archivestatus_' . $a->status), 'badge ' . $colour[$a->status]);
    return $badge . ($a->status === archives::BUILDING && $a->total
        ? ' ' . html_writer::span($str('archiveprogress', ['included' => $a->learners, 'total' => $a->total]), 'small') : '')
        . ((int) $a->outdated === archives::GROUPS_MISSING
            ? ' ' . html_writer::span($str('archivegroupsbadge'), 'badge bg-warning text-dark') : '');
};

echo $OUTPUT->header();

if ($archive) {
    // One archive.
    echo html_writer::div(html_writer::link($baseurl, '← ' . $str('archives')), 'mb-2');
    echo $OUTPUT->heading(s($archive->coursename));
    $building = $archive->status === archives::BUILDING;
    $canretry = archives::can_retry($archive);
    if ($archive->status === archives::INCOMPLETE) {
        $failed = archives::failed((int) $archive->id);
        echo $OUTPUT->notification(
            ($failed ? $str('archiveincompletewarning', $failed) : $str('archiveincompletenote'))
                . ($canretry ? ' ' . $str('archiveretrynote', archives::MAX_ATTEMPTS) : ''),
            \core\output\notification::NOTIFY_WARNING
        );
    } else if ($building && $canretry) {
        echo $OUTPUT->notification($str('archivestopped'), \core\output\notification::NOTIFY_WARNING);
    }
    if ((int) $archive->outdated !== 0) {
        $newer = archives::replacement($archive);
        $missing = (int) $archive->outdated === archives::GROUPS_MISSING;
        $note = s($str($missing ? 'archivegroupsmissing' : 'archivegroupsunknown'));
        $button = '';
        if ($newer) {
            $note .= ' ' . html_writer::link(new moodle_url($baseurl, ['id' => $newer->id]), $str('archivereplacedby'));
        } else if ($missing && !$archive->coursedeleted) {
            $button = $OUTPUT->single_button(
                new moodle_url($baseurl, ['action' => 'make', 'courseid' => $archive->courseid, 'sesskey' => sesskey()]),
                $str('archiveremake'),
                'post'
            );
        }
        echo $OUTPUT->notification($note, $missing && !$newer ? \core\output\notification::NOTIFY_WARNING
            : \core\output\notification::NOTIFY_INFO);
        // Not in the notice itself: Moodle removes forms from notices.
        echo $button !== '' ? html_writer::div($button, 'mb-3') : '';
    }
    $details = [
        get_string('status') => $status($archive),
        $str('archivecategory') => s($archive->categoryname),
        $str('archivedates') => s(($archive->startdate ? dates::date((int) $archive->startdate) : '-') . ' – '
            . ($archive->enddate ? dates::date((int) $archive->enddate) : '-')),
        $str('archivemade') => s(dates::datetime((int) $archive->timearchived) . ' (' . $str('archivereason_' . $archive->reason)
            . ')' . (($by = core_user::get_user($archive->archivedby)) ? ', ' . fullname($by) : '')),
        $str('archivelearners') => $archive->total > $archive->learners
            ? s($str('bulkcounts', ['included' => $archive->learners, 'total' => $archive->total])) : (int) $archive->learners,
        $str('archivesize') => display_size((int) $archive->size),
        $str('archivekeepuntil') => s(dates::date((int) $archive->keepuntil)),
        $str('archivecoursenow') => $archive->coursedeleted
            ? s($str('archivecoursedeleted', dates::date((int) $archive->coursedeleted)))
            : ($DB->record_exists('course', ['id' => $archive->courseid])
                ? html_writer::link(new moodle_url('/course/view.php', ['id' => $archive->courseid]), get_string('view'))
                : s($str('archivecoursegone'))),
    ];
    $table = new html_table();
    $table->attributes['class'] = 'generaltable';
    foreach ($details as $label => $value) {
        $table->data[] = [html_writer::tag('strong', s($label)), $value];
    }
    echo sticky_table::render($table);
    $buttons = [];
    if ($canretry) {
        $buttons[] = $OUTPUT->single_button(
            new moodle_url($baseurl, ['id' => $archive->id, 'action' => 'retry', 'sesskey' => sesskey()]),
            $str('archiveretry'),
            'post'
        );
    }
    if ((int) $archive->keepuntil <= time()) {
        $buttons[] = $OUTPUT->single_button(
            new moodle_url($baseurl, ['id' => $archive->id, 'action' => 'delete']),
            get_string('delete'),
            'get'
        );
    }
    if ($buttons) {
        echo html_writer::div(implode(' ', $buttons), 'mb-3 d-flex gap-2');
    }

    // The whole archive: prepared in the background, in parts.
    if (!$building) {
        echo $OUTPUT->heading($str('archivedownloads'), 3);
        echo html_writer::tag('p', $str('archivedownloadintro', (object) ['size' => display_size(archives::part_size())]));
        $parts = archives::download_files((int) $archive->id, (int) $USER->id);
        if (archives::download_pending((int) $archive->id, (int) $USER->id)) {
            echo $OUTPUT->notification($str('archivedownloadpending'), \core\output\notification::NOTIFY_INFO);
        } else {
            if ($parts) {
                $expires = (int) $parts[0]->get_timecreated() + archives::DOWNLOAD_DAYS * DAYSECS;
                echo html_writer::tag('p', html_writer::tag('strong', s($str('archivedownloadready', dates::date($expires)))));
                echo html_writer::alist(array_map(fn($file) => html_writer::link(moodle_url::make_pluginfile_url(
                    $file->get_contextid(),
                    $file->get_component(),
                    $file->get_filearea(),
                    $file->get_itemid(),
                    $file->get_filepath(),
                    $file->get_filename(),
                    true
                ), s($file->get_filename())) . ' (' . display_size((int) $file->get_filesize()) . ')', $parts));
            }
            echo html_writer::div($OUTPUT->single_button(
                new moodle_url($baseurl, ['id' => $archive->id, 'action' => 'download', 'sesskey' => sesskey()]),
                $str($parts ? 'archivedownloadagain' : 'archivedownload'),
                'post',
                $parts ? [] : ['primary' => true]
            ), 'mb-3');
        }
    }
    echo $OUTPUT->heading($str('archivelearners'), 3);

    $table = new html_table();
    $table->head = [get_string('fullnameuser'), get_string('idnumber'), get_string('status'), $str('bulkfile')];
    $table->attributes['class'] = 'generaltable';
    foreach (archives::get_users((int) $archive->id) as $row) {
        $table->data[] = [
            s($row->fullname),
            s($row->idnumber),
            s($row->status),
            $row->filename !== '' ? html_writer::link(new moodle_url($baseurl, ['id' => $archive->id, 'action' => 'file',
                'file' => $row->filename, 'sesskey' => sesskey()]), s($row->filename)) : '',
        ];
    }
    echo sticky_table::render($table);
    echo $OUTPUT->footer();
    exit;
}

// The list.
echo $OUTPUT->heading($str('archives'));
$auto = archives::auto_enabled() ? $str('archiveautoon', archives::after_days()) : $str('archiveautooff');
echo html_writer::tag('p', $str('archivesintro', (object) ['years' => archives::keep_years(), 'auto' => $auto]));

// Archives missing their group assignments' work.
$toremake = count(archives::courses_to_remake());
if ($toremake) {
    echo $OUTPUT->notification(s($str('archivesremakeintro', $toremake)), \core\output\notification::NOTIFY_WARNING);
    echo html_writer::div($OUTPUT->single_button(
        new moodle_url($baseurl, ['action' => 'remake', 'sesskey' => sesskey()]),
        $str('archivesremake'),
        'post'
    ), 'mb-4');
}

// Archive a course now.
$courses = [];
foreach ($DB->get_records_select('course', 'id <> ?', [SITEID], 'fullname', 'id, fullname, shortname') as $c) {
    $courses[$c->id] = format_string($c->fullname) . ' (' . format_string($c->shortname) . ')';
}
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $baseurl->out(false), 'class' => 'mb-4']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'make']);
echo html_writer::label($str('archivemakenow'), 'er-archive-course', false, ['class' => 'form-label']);
echo html_writer::start_div('d-flex gap-2 flex-wrap');
echo html_writer::select($courses, 'courseid', '', ['' => $str('archivechoosecourse')], ['id' => 'er-archive-course',
    'class' => 'form-select', 'style' => 'max-width: 40rem']);
echo html_writer::tag('button', $str('archivemake'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
echo html_writer::end_div();
echo html_writer::end_tag('form');

// Search.
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $baseurl->out(false), 'class' => 'mb-3 d-flex gap-2']);
echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'search', 'value' => $search, 'class' => 'form-control',
    'style' => 'max-width: 24rem', 'placeholder' => $str('archivesearch'), 'aria-label' => $str('archivesearch')]);
echo html_writer::tag('button', get_string('search'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
echo html_writer::end_tag('form');

$list = archives::get_all(0, $search);
if (!$list) {
    echo html_writer::tag('p', $str('archivesnone'), ['class' => 'text-muted']);
} else {
    $table = new html_table();
    $table->head = [$str('archivecourse'), $str('archivecategory'), $str('archivedates'), $str('archivemade'),
        get_string('status'), $str('archivelearners'), $str('archivekeepuntil')];
    $table->attributes['class'] = 'generaltable';
    foreach ($list as $a) {
        $table->data[] = [
            html_writer::link(new moodle_url($baseurl, ['id' => $a->id]), s($a->coursename))
                . ($a->coursedeleted ? ' ' . html_writer::span($str('archivecoursedeletedbadge'), 'badge bg-secondary') : ''),
            s($a->categoryname),
            s(($a->startdate ? dates::date((int) $a->startdate) : '-') . ' – '
                . ($a->enddate ? dates::date((int) $a->enddate) : '-')),
            s(dates::date((int) $a->timearchived) . ' (' . $str('archivereason_' . $a->reason) . ')'),
            $status($a),
            (int) $a->learners,
            s(dates::date((int) $a->keepuntil)),
        ];
    }
    echo sticky_table::render($table);
}
echo $OUTPUT->footer();
