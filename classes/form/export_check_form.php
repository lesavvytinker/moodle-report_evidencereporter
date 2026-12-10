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

/**
 * Form: raise an improvement in the continuous improvement register.
/**
 * Form: check a file against the export register.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class export_check_form extends \moodleform {
    /**
     * Definition.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $mform->addElement('header', 'checkhdr', get_string('exportcheck', 'report_evidencereporter'));
        $mform->addElement('static', 'checkintro', '', get_string('exportcheckintro', 'report_evidencereporter'));
        $mform->addElement('filepicker', 'file', get_string('file'), null, ['accepted_types' => '*',
            'maxbytes' => 0]);
        $mform->addRule('file', null, 'required', null, 'client');
        $this->add_action_buttons(false, get_string('exportcheckbutton', 'report_evidencereporter'));
    }
}
