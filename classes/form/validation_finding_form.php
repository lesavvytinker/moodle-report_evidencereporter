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
 * Form: a validation finding (a strength, or an improvement with the action agreed, who owns it and when it's due).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_finding_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key) => terms::str($key);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', $this->_customdata['action'] ?? 'addfinding');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement('hidden', 'findingid', 0);
        $mform->setType('findingid', PARAM_INT);
        $suggest = !empty($this->_customdata['suggest']);

        $types = [];
        foreach (\report_evidencereporter\local\validation::FINDING_TYPES as $type) {
            $types[$type] = $str('validationfinding_' . $type);
        }
        $mform->addElement('select', 'type', $str('validationfindingtype'), $types);
        $mform->setDefault('type', 'improvement');
        $mform->addElement('textarea', 'finding', $str('validationfinding'), ['rows' => 3, 'cols' => 70]);
        $mform->setType('finding', PARAM_TEXT);
        $mform->addRule('finding', null, 'required', null, 'client');
        $mform->addElement('textarea', 'actiontext', $str($suggest ? 'validationsuggestedaction' : 'validationaction'), [
            'rows' => 2, 'cols' => 70]);
        $mform->setType('actiontext', PARAM_TEXT);
        $mform->hideIf('actiontext', 'type', 'eq', 'strength');
        if (!$suggest) {
            $mform->addElement('autocomplete', 'ownerid', $str('validationactionowner'), $this->_customdata['owners'] ?? [], [
                'ajax' => 'core_user/form_user_selector',
                'multiple' => false,
            ]);
            $mform->hideIf('ownerid', 'type', 'eq', 'strength');
            $mform->addElement('date_selector', 'duedate', $str('validationactiondue'), ['optional' => true]);
            $mform->hideIf('duedate', 'type', 'eq', 'strength');
        }
        $label = $this->_customdata['button'] ?? ($suggest ? 'validationfindingsuggest' : 'validationfindingadd');
        if (!empty($this->_customdata['cancel'])) {
            $this->add_action_buttons(true, $str($label));
        } else {
            $this->add_action_buttons(false, $str($label));
        }
    }

    /**
     * Validation: an improvement needs an action and an owner.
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
        if (($data['type'] ?? '') === 'improvement') {
            if (empty($this->_customdata['suggest']) && trim((string) ($data['actiontext'] ?? '')) === '') {
                $errors['actiontext'] = get_string('validationactionneeded', 'report_evidencereporter');
            }
            if (empty($this->_customdata['suggest']) && empty($data['ownerid'])) {
                $errors['ownerid'] = get_string('validationownerneeded', 'report_evidencereporter');
            }
        }
        return $errors;
    }
}
