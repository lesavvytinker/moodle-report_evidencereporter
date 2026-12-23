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
/**
 * Form: record who an export was sent to, and why.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class export_note_form extends \moodleform {
    /**
     * Definition.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', 'note');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement('textarea', 'sentto', get_string('exportsentto', 'report_evidencereporter'), ['rows' => 3,
            'cols' => 60]);
        $mform->setType('sentto', PARAM_TEXT);
        $mform->addHelpButton('sentto', terms::help('exportsentto'), 'report_evidencereporter');
        $this->add_action_buttons();
    }
}
