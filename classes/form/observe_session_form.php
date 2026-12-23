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
 * Form: start an observation session on a checklist, for a group or one learner: the date, the setting and who's
 * observing.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observe_session_form extends \moodleform {
    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key) => terms::str($key);
        $mform->addElement('hidden', 'cmid');
        $mform->setType('cmid', PARAM_INT);
        $mform->addElement('hidden', 'start');
        $mform->setType('start', PARAM_ALPHA);
        if ($this->_customdata['mode'] === 'learner') {
            $mform->addElement('autocomplete', 'userid', $str('obslearner'), ['' => ''] + $this->_customdata['learners']);
            $mform->addRule('userid', null, 'required', null, 'client');
        } else {
            $mform->addElement('select', 'groupid', $str('obsgroup'), $this->_customdata['groups']);
            $mform->addHelpButton('groupid', terms::help('obsgroup'), 'report_evidencereporter');
        }
        $mform->addElement('date_selector', 'observedate', $str('obsdate'));
        $mform->addElement('text', 'setting', $str('obssetting'), ['size' => 50, 'maxlength' => 255]);
        $mform->setType('setting', PARAM_TEXT);
        $mform->addHelpButton('setting', terms::help('obssetting'), 'report_evidencereporter');
        $mform->addElement('select', 'observerid', $str('obsobserver'), $this->_customdata['observers']);
        $this->add_action_buttons(true, $str('obsstart'));
    }

    #[\Override]
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if ($this->_customdata['mode'] === 'learner' && !isset($this->_customdata['learners'][(int) ($data['userid'] ?? 0)])) {
            $errors['userid'] = get_string('required');
        }
        return $errors;
    }
}
