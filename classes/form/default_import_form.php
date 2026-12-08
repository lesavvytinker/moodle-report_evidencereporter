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
require_once($CFG->libdir . '/csvlib.class.php');

/**
 * Upload learners' RA and LLN defaults as a CSV file (for example, LLN results exported from the SMS).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class default_import_form extends \moodleform {
    /**
     * Definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'contextid', $this->_customdata['contextid']);
        $mform->setType('contextid', PARAM_INT);
        $mform->addElement('hidden', 'action', 'import');
        $mform->setType('action', PARAM_ALPHA);

        $mform->addElement('filepicker', 'csvfile', get_string('file'), null, ['accepted_types' => ['.csv', '.txt']]);
        $mform->addRule('csvfile', null, 'required');
        $mform->addElement('select', 'userfield', get_string('ddefimportuserfield', 'report_evidencereporter'), [
            'email' => get_string('email'),
            'username' => get_string('username'),
            'idnumber' => get_string('idnumber'),
        ]);
        $mform->addElement('select', 'delimiter', get_string('csvdelimiter', 'tool_uploaduser'),
            \csv_import_reader::get_delimiter_list());
        $mform->setDefault('delimiter', 'comma');
        $mform->addElement('select', 'encoding', get_string('encoding', 'tool_uploaduser'), \core_text::get_encodings());
        $mform->setDefault('encoding', 'UTF-8');
        $this->add_action_buttons(false, get_string('ddefimportbutton', 'report_evidencereporter'));
    }
}
