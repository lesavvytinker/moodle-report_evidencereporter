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
 * Form: add a validator, from this site or from outside, with their independence declaration.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_validator_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key) => terms::str($key);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', 'addvalidator');
        $mform->setType('action', PARAM_ALPHA);

        $mform->addElement('autocomplete', 'userid', $str('validatoruser'), [], [
            'ajax' => 'core_user/form_user_selector',
            'multiple' => false,
            'noselectionstring' => $str('validatorexternal'),
        ]);
        $mform->addHelpButton('userid', 'validatoruser', 'report_evidencereporter');
        // Their credentials, currency and any part in the sample, beside the box once someone's chosen (validator_info.js).
        $mform->addElement('html', \html_writer::div('', 'er-validatorinfo', ['data-region' => 'er-validatorinfo',
            'aria-live' => 'polite', 'hidden' => 'hidden', 'data-url' => (new \moodle_url(
                '/report/evidencereporter/validator_info.php'
            ))->out(false)]));
        $mform->addElement('text', 'name', $str('validatorname'), ['size' => 50]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addElement('text', 'organisation', $str('validatororganisation'), ['size' => 50]);
        $mform->setType('organisation', PARAM_TEXT);
        $mform->addElement('textarea', 'credentials', $str('validatorcredentials'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('credentials', PARAM_TEXT);
        $mform->addHelpButton('credentials', terms::help('validatorcredentials'), 'report_evidencereporter');

        $mform->addElement('advcheckbox', 'designed', '', $str('validatordesigned'));
        $mform->addElement('advcheckbox', 'delivered', '', $str('validatordelivered'));
        $mform->addElement('advcheckbox', 'independent', '', $str('validatorindependent'));
        $mform->addElement('advcheckbox', 'declared', $str('validatordeclaration'), $str('validatordeclarationexternal'));
        $mform->addHelpButton('declared', terms::help('validatordeclaration'), 'report_evidencereporter');
        $this->add_action_buttons(false, $str('validatoradd'));
    }

    /**
     * Validation: a site user, or a name for someone from outside.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if (empty($data['userid']) && trim((string) ($data['name'] ?? '')) === '') {
            $errors['name'] = get_string('validatorneedsname', 'report_evidencereporter');
        }
        return $errors;
    }
}
