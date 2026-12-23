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

namespace report_evidencereporter\form;

use report_evidencereporter\local\terms;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form: one Evidence Reporter email's subject, message and sign-off.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class email_template_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $mform->addElement('hidden', 'email');
        $mform->setType('email', PARAM_ALPHA);
        $mform->addElement('hidden', 'action', 'save');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement('static', 'placeholders', $str('emailplaceholders'), $this->_customdata['placeholders'] ?? '');
        $mform->addElement('text', 'subject', $str('emailsubject'), ['size' => 70]);
        $mform->setType('subject', PARAM_RAW);
        $mform->addRule('subject', null, 'required', null, 'client');
        $mform->addElement('textarea', 'message', $str('emailmessage'), ['rows' => 10, 'cols' => 70]);
        $mform->setType('message', PARAM_RAW);
        $mform->addRule('message', null, 'required', null, 'client');
        $mform->addElement('static', 'locked', $str('emaillocked'), $this->_customdata['locked'] ?? '');
        $mform->addElement('textarea', 'signoff', $str('emailsignoffown'), ['rows' => 3, 'cols' => 70]);
        $mform->setType('signoff', PARAM_RAW);
        $mform->addHelpButton('signoff', 'emailsignoffown', 'report_evidencereporter');
        $this->add_action_buttons(true, $str('emailsave'));
    }

    /**
     * Validation: no links of their own; a subject and a message.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        foreach (['subject', 'message', 'signoff'] as $field) {
            $value = trim((string) ($data[$field] ?? ''));
            if ($field !== 'signoff' && $value === '') {
                $errors[$field] = get_string('required');
            } else if (\report_evidencereporter\local\email_templates::has_link($value)) {
                $errors[$field] = get_string('emailnolinks', 'report_evidencereporter');
            }
        }
        return $errors;
    }
}
