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
 * Form: raise an improvement in the continuous improvement register.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class improvement_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key) => terms::str($key);
        $mform->addElement('hidden', 'action', 'add');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement('hidden', 'cmid', 0);
        $mform->setType('cmid', PARAM_INT);

        $sources = [];
        foreach (\report_evidencereporter\local\improvements::SOURCES as $source) {
            $sources[$source] = $str('cisource_' . $source);
        }
        $mform->addElement('select', 'source', $str('cisource'), $sources);
        if (!empty($this->_customdata['toolname'])) {
            $mform->addElement('static', 'toolname', $str('assessment'), s($this->_customdata['toolname']));
        } else {
            $mform->addElement('course', 'courseid', get_string('course'), ['multiple' => false]);
        }
        $mform->addElement('textarea', 'finding', $str('cifinding'), ['rows' => 3, 'cols' => 70]);
        $mform->setType('finding', PARAM_TEXT);
        $mform->addRule('finding', null, 'required', null, 'client');
        $mform->addElement('textarea', 'actiontext', $str('validationaction'), ['rows' => 2, 'cols' => 70]);
        $mform->setType('actiontext', PARAM_TEXT);
        $mform->addElement('autocomplete', 'ownerid', $str('validationactionowner'), [], [
            'ajax' => 'core_user/form_user_selector',
            'multiple' => false,
        ]);
        $mform->addElement('date_selector', 'duedate', $str('validationactiondue'), ['optional' => true]);
        $this->add_action_buttons(false, $str('ciadd'));
    }

    /**
     * Validation: what was found, the action and who's responsible.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if (trim((string) ($data['finding'] ?? '')) === '') {
            $errors['finding'] = get_string('required');
        }
        if (trim((string) ($data['actiontext'] ?? '')) === '') {
            $errors['actiontext'] = get_string('validationactionneeded', 'report_evidencereporter');
        }
        if (empty($data['ownerid'])) {
            $errors['ownerid'] = get_string('validationownerneeded', 'report_evidencereporter');
        }
        return $errors;
    }
}
