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
 * Form: log or change work placement hours: the date, the hours and what the learner did.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class placement_entry_form extends \moodleform {
    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key) => terms::str($key);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'entry');
        $mform->setType('entry', PARAM_INT);
        $mform->addElement('hidden', 'action', 'entry');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement('date_selector', 'entrydate', get_string('date'));
        $mform->addElement('text', 'hours', $str('plchours'), ['size' => 6]);
        $mform->setType('hours', PARAM_RAW_TRIMMED);
        $mform->addRule('hours', null, 'required', null, 'client');
        $mform->addHelpButton('hours', 'plchours', 'report_evidencereporter');
        $mform->addElement('textarea', 'activities', $str('plcactivities'), ['rows' => 4, 'cols' => 60]);
        $mform->setType('activities', PARAM_TEXT);
        $mform->addRule('activities', null, 'required', null, 'client');
        $mform->addHelpButton('activities', terms::help('plcactivities'), 'report_evidencereporter');
        $this->add_action_buttons(true, $str($this->_customdata['editing'] ?? false ? 'plcsaveentry' : 'plcaddentry'));
    }

    #[\Override]
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (placements::parse_hours((string) ($data['hours'] ?? '')) === null) {
            $errors['hours'] = get_string('plchoursinvalid', 'report_evidencereporter');
        }
        if (!empty($data['entrydate']) && $data['entrydate'] > time() + DAYSECS) {
            $errors['entrydate'] = get_string('plcfuture', 'report_evidencereporter');
        }
        if (trim((string) ($data['activities'] ?? '')) === '') {
            $errors['activities'] = get_string('required');
        }
        return $errors;
    }
}
