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
 * Form: a validator's own independence declaration, on My validations.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_declaration_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key) => terms::str($key);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', 'declare');
        $mform->setType('action', PARAM_ALPHA);

        $mform->addElement('advcheckbox', 'designed', $str('validatorroles'), $str('validatordesigned'));
        $mform->addElement('advcheckbox', 'delivered', '', $str('validatordelivered'));
        $mform->addElement('advcheckbox', 'independent', '', $str('validatorindependent'));
        $mform->addElement('advcheckbox', 'declared', $str('validatordeclaration'), $str('validatordeclarationself'));
        $this->add_action_buttons(false, $str('validatordeclarebutton'));
    }

    /**
     * Validation: the declaration has to be ticked.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if (empty($data['declared'])) {
            $errors['declared'] = get_string('validatordeclareneeded', 'report_evidencereporter');
        }
        return $errors;
    }
}
