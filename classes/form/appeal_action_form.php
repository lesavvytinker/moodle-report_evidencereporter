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
 * Form: act on an appeal: assign the reviewer, record the outcome, withdraw it, or record a referral for independent
 * review.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appeal_action_form extends \moodleform {
    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $action = $this->_customdata['action'];
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', $action);
        $mform->setType('action', PARAM_ALPHA);
        switch ($action) {
            case 'assign':
                $mform->addElement('static', 'assignintro', '', $str('appealassignintro'));
                $mform->addElement('select', 'reviewerid', $str('appealreviewer'), ['' => ''] + $this->_customdata['reviewers']);
                $mform->addRule('reviewerid', null, 'required', null, 'client');
                $mform->addElement('date_selector', 'duedate', $str('appealdue'));
                $button = $str('appealassign');
                break;
            case 'decide':
                $mform->addElement('static', 'decideintro', '', $str('appealdecideintro'));
                $mform->addElement('radio', 'upheld', $str('appealoutcomechoice'), $str('appealstatus_upheld'), 1);
                $mform->addElement('radio', 'upheld', '', $str('appealstatus_notupheld'), 0);
                $mform->addRule('upheld', null, 'required', null, 'client');
                $mform->addElement('textarea', 'outcome', $str('appealoutcome'), ['rows' => 5, 'cols' => 60]);
                $mform->setType('outcome', PARAM_TEXT);
                $mform->addRule('outcome', null, 'required', null, 'client');
                $mform->addElement('textarea', 'nextsteps', $str('appealnextsteps'), ['rows' => 3, 'cols' => 60]);
                $mform->setType('nextsteps', PARAM_TEXT);
                $mform->addHelpButton('nextsteps', terms::help('appealnextsteps'), 'report_evidencereporter');
                $button = $str('appealdecide');
                break;
            case 'withdraw':
                $mform->addElement('textarea', 'note', $str('appealwithdrawnote'), ['rows' => 3, 'cols' => 60]);
                $mform->setType('note', PARAM_TEXT);
                $mform->addRule('note', null, 'required', null, 'client');
                $button = $str('appealwithdraw');
                break;
            default:
                $mform->addElement('static', 'referintro', '', $str('appealreferintro'));
                $mform->addElement('text', 'externalto', $str('appealexternalto'), ['size' => 50, 'maxlength' => 255]);
                $mform->setType('externalto', PARAM_TEXT);
                $mform->addRule('externalto', null, 'required', null, 'client');
                $mform->addElement('textarea', 'externalnote', get_string('notes'), ['rows' => 3, 'cols' => 60]);
                $mform->setType('externalnote', PARAM_TEXT);
                $button = $str('appealrefer');
        }
        $this->add_action_buttons(true, $button);
    }

    #[\Override]
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $action = $this->_customdata['action'];
        if ($action === 'assign' && !isset($this->_customdata['reviewers'][(int) ($data['reviewerid'] ?? 0)])) {
            $errors['reviewerid'] = get_string('required');
        }
        $required = ['decide' => 'outcome', 'withdraw' => 'note', 'refer' => 'externalto'];
        if (isset($required[$action]) && trim((string) ($data[$required[$action]] ?? '')) === '') {
            $errors[$required[$action]] = get_string('required');
        }
        if ($action === 'decide' && !isset($data['upheld'])) {
            $errors['upheld'] = get_string('required');
        }
        return $errors;
    }
}
