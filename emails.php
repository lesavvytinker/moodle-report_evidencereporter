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
 * Emails: the wording of each email Evidence Reporter sends, and the header, sign-off, footer and colour they share. The
 * details and links each email carries are locked.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use report_evidencereporter\local\email_templates;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$email = optional_param('email', '', PARAM_ALPHA);
$action = optional_param('action', '', PARAM_ALPHA);

admin_externalpage_setup('report_evidencereporter_emails');
$str = fn($key, $a = null) => terms::str($key, $a);
$listurl = new moodle_url('/report/evidencereporter/emails.php');
if ($email !== '' && !array_key_exists($email, email_templates::EMAILS)) {
    throw new moodle_exception('invalidparameter', 'debug');
}
$placeholderlist = fn(array $names) => implode(' ', array_map(
    fn($p) => html_writer::tag('code', '{' . $p . '}', ['title' => $str('emailph_' . $p)]),
    $names
)) . html_writer::div($str('emailplaceholdershelp'), 'small text-muted');
// An email as it would look, with made-up details.
$preview = function (string $email) use ($str): string {
    [$values, $locked] = email_templates::sample($email);
    global $USER;
    $built = email_templates::compose($email, $values, $locked, $USER);
    $out = html_writer::tag('p', html_writer::tag('strong', $str('emailsubject') . ': ') . s($built->subject));
    $out .= $built->html !== '' ? html_writer::div($built->html, 'border p-2 mb-2 bg-white')
        : html_writer::tag('pre', s($built->text), ['class' => 'border p-2 bg-white']);
    return $out;
};

// One email.
if ($email !== '') {
    $url = new moodle_url($listurl, ['email' => $email]);
    $PAGE->set_url($url);
    $PAGE->navbar->add($str('email_' . $email), $url);
    if ($action === 'reset') {
        require_sesskey();
        email_templates::reset($email);
        redirect($url, $str('emailresetdone'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    [, $locked] = email_templates::sample($email);
    $lockeditems = array_map(fn($item) => count($item) === 1 ? s($item[0]) : s($item[0]) . ($item[1] instanceof moodle_url
        ? ' ' . html_writer::span($str('emaillink'), 'badge bg-secondary') : ': …'), $locked);
    $form = new \report_evidencereporter\form\email_template_form($url, [
        'placeholders' => $placeholderlist(email_templates::placeholders($email)),
        'locked' => html_writer::div($str('emaillockedhelp'), 'small text-muted mb-1')
            . html_writer::alist($lockeditems, ['class' => 'small mb-0 text-muted']),
    ]);
    $current = email_templates::get($email);
    $form->set_data(['email' => $email, 'subject' => $current->subject, 'message' => $current->message,
        'signoff' => $current->signoff]);
    if ($form->is_cancelled()) {
        redirect($listurl);
    }
    if ($data = $form->get_data()) {
        email_templates::save($email, $data);
        redirect($url, $str('emailsaved'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('email_' . $email));
    echo html_writer::tag('p', $str('emailto_' . $email));
    $form->display();
    if ($current->customised) {
        echo $OUTPUT->single_button(
            new moodle_url($url, ['action' => 'reset', 'sesskey' => sesskey()]),
            $str('emailreset'),
            'post'
        );
    }
    echo $OUTPUT->heading($str('emailpreview'), 3);
    echo html_writer::tag('p', $str('emailpreviewhelp'), ['class' => 'small text-muted']);
    echo $preview($email);
    echo html_writer::div(html_writer::link($listurl, $str('emailback')), 'mt-3');
    echo $OUTPUT->footer();
    die;
}

// The list, and the parts every email shares.
$siteform = new \report_evidencereporter\form\email_site_form($listurl, [
    'placeholders' => $placeholderlist(email_templates::COMMON),
]);
$site = email_templates::site();
$siteform->set_data(['header' => $site->header, 'signoff' => $site->signoff, 'footer' => $site->footer,
    'colour' => (string) get_config('report_evidencereporter', 'emailcolour') ?: email_templates::COLOUR,
    'html' => (int) $site->html]);
if ($data = $siteform->get_data()) {
    email_templates::save_site($data);
    redirect($listurl, $str('emailsaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('emails'));
echo html_writer::tag('p', $str('emailsintro'));
$table = new html_table();
$table->head = [$str('emailname'), $str('emailsentto'), $str('emailsubject'), ''];
foreach (array_keys(email_templates::EMAILS) as $key) {
    $t = email_templates::get($key);
    $table->data[] = [
        html_writer::link(new moodle_url($listurl, ['email' => $key]), $str('email_' . $key))
            . ($t->customised ? ' ' . html_writer::span($str('emailcustomised'), 'badge bg-info') : ''),
        $str('emailto_' . $key),
        s($t->subject),
        html_writer::link(new moodle_url($listurl, ['email' => $key]), get_string('edit')),
    ];
}
echo sticky_table::render($table);
echo $OUTPUT->heading($str('emailsite'), 3);
echo html_writer::tag('p', $str('emailsiteintro'));
$siteform->display();
echo $OUTPUT->heading($str('emailpreview'), 3);
echo $preview('reviewrequested');
echo $OUTPUT->footer();
