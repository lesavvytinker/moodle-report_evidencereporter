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
 * Credit transfer: record units learners already hold from elsewhere, recognised without assessment.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use report_evidencereporter\local\credit_transfer;
use report_evidencereporter\local\dates;
use report_evidencereporter\local\marking;
use report_evidencereporter\local\scope;
use report_evidencereporter\local\signoff;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$courseid = required_param('courseid', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

$course = get_course($courseid);
require_login($course, false);
terms::use_course((int) $course->id);
$context = context_course::instance($course->id);
require_capability(signoff::CAPABILITY_ANY, $context);
require_capability('moodle/competency:competencygrade', $context);
if (!\core_competency\api::is_enabled()) {
    throw new moodle_exception('competenciesarenotenabled', 'core_competency');
}
$url = new moodle_url('/report/evidencereporter/credittransfer.php', ['courseid' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');
$str = fn($key, $a = null) => terms::str($key, $a);
$PAGE->set_title($str('ct') . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));
navigation_node::override_active_url(new moodle_url('/report/evidencereporter/signoff.php', ['courseid' => $course->id]));

if ($action === 'remove' && confirm_sesskey()) {
    $id = required_param('id', PARAM_INT);
    $DB->get_record(credit_transfer::TABLE, ['id' => $id, 'courseid' => $course->id], 'id', MUST_EXIST);
    credit_transfer::remove($id);
    redirect($url, $str('ctremoved'), null, \core\output\notification::NOTIFY_INFO);
}

$units = [];
foreach (marking::get_units((int) $course->id) as $unit) {
    $units[(int) $unit->id] = scope::unit_label($DB->get_record('competency', ['id' => $unit->id], 'id, shortname, idnumber'));
}
$learners = [];
foreach (get_enrolled_users($context, '', 0, 'u.*', 'u.lastname, u.firstname') as $user) {
    $learners[(int) $user->id] = fullname($user) . ($user->idnumber !== '' ? ' (' . $user->idnumber . ')' : '');
}

$form = new report_evidencereporter\form\credit_transfer_form($url, ['courseid' => $course->id, 'learners' => $learners,
    'units' => $units]);
if ($data = $form->get_data()) {
    $count = 0;
    foreach ((array) $data->unitids as $unitid) {
        if (isset($units[(int) $unitid]) && isset($learners[(int) $data->userid])) {
            credit_transfer::grant((int) $course->id, (int) $data->userid, (int) $unitid, [
                'issuer' => $data->issuer,
                'achieved' => (int) ($data->achieved ?? 0),
                'verified' => $data->verified,
                'note' => $data->note,
            ]);
            $count++;
        }
    }
    redirect($url, $str('ctgranted', $count), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('ct'));
echo html_writer::tag('p', $str('ctintro'));
if (!$units) {
    echo $OUTPUT->notification($str('ctnounits'), 'warning', false);
} else {
    $form->display();
}

$records = credit_transfer::for_course((int) $course->id);
echo html_writer::div('', 'my-4');
echo $OUTPUT->heading($str('ctrecorded'), 3);
if (!$records) {
    echo html_writer::tag('p', $str('ctnone'), ['class' => 'text-muted']);
} else {
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm generaltable';
    $table->head = [$str('ctlearner'), $str('recunit'), $str('ctissuer'), $str('ctachieved'), $str('ctverified'),
        $str('ctnote'), $str('ctrecordedby'), ''];
    foreach ($records as $record) {
        $user = core_user::get_user((int) $record->userid);
        $by = $record->recordedby ? core_user::get_user((int) $record->recordedby) : null;
        $unit = $DB->get_record('competency', ['id' => $record->competencyid], 'id, shortname, idnumber');
        $removeurl = new moodle_url($url, ['action' => 'remove', 'id' => $record->id, 'sesskey' => sesskey()]);
        $table->data[] = [
            $user ? s(fullname($user)) : '-',
            $unit ? s(scope::unit_label($unit)) : '-',
            s($record->issuer),
            $record->achieved ? dates::date((int) $record->achieved) : '',
            s($str('ctverified_' . $record->verified)),
            s((string) $record->note),
            ($by ? s(fullname($by)) : '') . '<br><span class="small text-muted">' . dates::datetime((int) $record->timecreated)
                . '</span>',
            $OUTPUT->action_link(
                $removeurl,
                $str('ctremove'),
                new confirm_action($str('ctremoveconfirm')),
                ['class' => 'btn btn-sm btn-outline-secondary']
            ),
        ];
    }
    echo sticky_table::render($table);
}
echo $OUTPUT->footer();
