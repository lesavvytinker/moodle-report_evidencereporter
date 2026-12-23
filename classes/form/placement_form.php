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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

use report_evidencereporter\local\placements;
use report_evidencereporter\local\terms;

/**
 * Form: set up or change a learner's work placement: the workplace, the supervisor (whose email gets the sign-off
 * link), the dates and the hours required.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class placement_form extends \moodleform {
    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key) => terms::str($key);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'courseid');
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('hidden', 'action', 'edit');
        $mform->setType('action', PARAM_ALPHA);
        if (empty($this->_customdata['editing'])) {
            $mform->addElement('autocomplete', 'userid', $str('plclearner'), ['' => ''] + $this->_customdata['learners']);
            $mform->addRule('userid', null, 'required', null, 'client');
        }
        $mform->addElement('text', 'workplace', $str('plcworkplace'), ['size' => 50, 'maxlength' => 255]);
        $mform->setType('workplace', PARAM_TEXT);
        $mform->addRule('workplace', null, 'required', null, 'client');
        $mform->addElement('text', 'supervisorname', $str('plcsupervisorname'), ['size' => 40, 'maxlength' => 255]);
        $mform->setType('supervisorname', PARAM_TEXT);
        $mform->addRule('supervisorname', null, 'required', null, 'client');
        $mform->addElement('text', 'supervisoremail', $str('plcsupervisoremail'), ['size' => 40, 'maxlength' => 255]);
        $mform->setType('supervisoremail', PARAM_RAW_TRIMMED);
        $mform->addRule('supervisoremail', null, 'required', null, 'client');
        $mform->addHelpButton('supervisoremail', terms::help('plcsupervisoremail'), 'report_evidencereporter');
        $mform->addElement('text', 'supervisorrole', $str('plcsupervisorrole'), ['size' => 40, 'maxlength' => 255]);
        $mform->setType('supervisorrole', PARAM_TEXT);
        $mform->addElement('text', 'supervisorphone', $str('plcsupervisorphone'), ['size' => 20, 'maxlength' => 50]);
        $mform->setType('supervisorphone', PARAM_TEXT);
        $mform->addElement('date_selector', 'startdate', $str('plcstart'), ['optional' => true]);
        $mform->addElement('date_selector', 'enddate', $str('plcend'), ['optional' => true]);
        $mform->addElement('text', 'hoursrequired', $str('plchoursrequired'), ['size' => 6]);
        $mform->setType('hoursrequired', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('hoursrequired', terms::help('plchoursrequired'), 'report_evidencereporter');
        $mform->addElement('textarea', 'notes', $str('plcnotes'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('notes', PARAM_TEXT);
        $this->add_action_buttons(true);
    }

    #[\Override]
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $str = fn($key) => terms::str($key);
        if (empty($this->_customdata['editing']) && !isset($this->_customdata['learners'][(int) ($data['userid'] ?? 0)])) {
            $errors['userid'] = get_string('required');
        }
        if (!validate_email(trim((string) ($data['supervisoremail'] ?? '')))) {
            $errors['supervisoremail'] = get_string('invalidemail');
        }
        $hours = trim((string) ($data['hoursrequired'] ?? ''));
        if ($hours !== '' && (!is_numeric(str_replace(',', '.', $hours)) || (float) str_replace(',', '.', $hours) < 0)) {
            $errors['hoursrequired'] = $str('plchoursinvalid');
        }
        if (!empty($data['startdate']) && !empty($data['enddate']) && $data['enddate'] < $data['startdate']) {
            $errors['enddate'] = $str('plcendbeforestart');
        }
        return $errors;
    }

    /**
     * The form's data with the hours required as minutes.
     *
     * @return \stdClass|null
     */
    public function get_placement(): ?\stdClass {
        $data = $this->get_data();
        if (!$data) {
            return null;
        }
        $hours = trim((string) ($data->hoursrequired ?? ''));
        $data->minutesrequired = $hours === '' ? 0 : (int) round((float) str_replace(',', '.', $hours) * 60);
        return $data;
    }

    /**
     * Form values from a placement.
     *
     * @param \stdClass $placement
     * @return array
     */
    public static function values(\stdClass $placement): array {
        $values = (array) $placement;
        $values['hoursrequired'] = (int) $placement->minutesrequired ? placements::hours((int) $placement->minutesrequired) : '';
        return $values;
    }
}
