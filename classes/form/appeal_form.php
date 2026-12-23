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
 * Form: lodge an appeal against an assessment decision: the assessment and/or unit, and the grounds. Staff lodging
 * for a learner choose the learner too.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appeal_form extends \moodleform {
    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $mform->addElement('hidden', 'courseid');
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('hidden', 'action', 'lodge');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement('static', 'appealintro', '', $str('appealintro', $this->_customdata['days']));
        if (!empty($this->_customdata['learners'])) {
            $mform->addElement('autocomplete', 'userid', $str('appeallearner'), ['' => ''] + $this->_customdata['learners']);
            $mform->addRule('userid', null, 'required', null, 'client');
        }
        $mform->addElement('select', 'cmid', $str('appealassessment'), [0 => $str('appealnone')] + $this->_customdata['cms']);
        $mform->addElement('select', 'competencyid', $str('appealunit'), [0 => $str('appealnone')] + $this->_customdata['units']);
        $mform->addHelpButton('competencyid', terms::help('appealunit'), 'report_evidencereporter');
        $mform->addElement('textarea', 'grounds', $str('appealgrounds'), ['rows' => 6, 'cols' => 60]);
        $mform->setType('grounds', PARAM_TEXT);
        $mform->addRule('grounds', null, 'required', null, 'client');
        $mform->addHelpButton('grounds', terms::help('appealgrounds'), 'report_evidencereporter');
        $this->add_action_buttons(true, $str('appeallodge'));
    }

    #[\Override]
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (empty($data['cmid']) && empty($data['competencyid'])) {
            $errors['cmid'] = get_string('appealchooseone', 'report_evidencereporter');
        }
        if (!empty($data['cmid']) && !isset($this->_customdata['cms'][(int) $data['cmid']])) {
            $errors['cmid'] = get_string('required');
        }
        if (!empty($data['competencyid']) && !isset($this->_customdata['units'][(int) $data['competencyid']])) {
            $errors['competencyid'] = get_string('required');
        }
        if (!empty($this->_customdata['learners']) && !isset($this->_customdata['learners'][(int) ($data['userid'] ?? 0)])) {
            $errors['userid'] = get_string('required');
        }
        if (trim((string) ($data['grounds'] ?? '')) === '') {
            $errors['grounds'] = get_string('required');
        }
        return $errors;
    }
}
