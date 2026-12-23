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
 * Form: record a validator's confirmation for them (an external validator, or one who confirmed outside Moodle), with a
 * note saying how they confirmed and any file such as a signed report.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_confirm_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'validatorid');
        $mform->setType('validatorid', PARAM_INT);
        $mform->addElement('hidden', 'action', 'recordconfirm');
        $mform->setType('action', PARAM_ALPHA);

        $mform->addElement('static', 'statement', '', $str('validatorconfirmstatementfor', s($this->_customdata['name'])));
        $mform->addElement('textarea', 'note', $str('validatorconfirmnote'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('note', PARAM_TEXT);
        $mform->addRule('note', null, 'required', null, 'client');
        $mform->addHelpButton('note', terms::help('validatorconfirmnote'), 'report_evidencereporter');
        $mform->addElement(
            'filemanager',
            'files',
            $str('validatorconfirmfiles'),
            null,
            ['subdirs' => 0, 'maxfiles' => 5, 'accepted_types' => ['document', 'image']]
        );
        $this->add_action_buttons(true, $str('validatorconfirmrecord'));
    }

    /**
     * Validation: the note can't be only spaces.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if (trim((string) ($data['note'] ?? '')) === '') {
            $errors['note'] = terms::str('validatorconfirmnoteneeded');
        }
        return $errors;
    }
}
