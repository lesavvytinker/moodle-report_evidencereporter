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
 * Form: start a pre-use review of an assessment tool. First choose the course, then the activity in it.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_preuse_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $tools = $this->_customdata['tools'] ?? null;
        $mform->addElement('hidden', 'action', 'createpre');
        $mform->setType('action', PARAM_ALPHA);
        if ($tools === null) {
            $mform->addElement('course', 'courseid', get_string('course'));
            $mform->addRule('courseid', null, 'required', null, 'client');
            $this->add_action_buttons(false, get_string('next'));
            return;
        }
        $mform->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('static', 'coursename', get_string('course'), s($this->_customdata['coursename']));
        $mform->addElement('select', 'cmid', $str('preusetool'), $tools);
        $mform->addElement('text', 'name', $str('validationname'), ['size' => 60]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addHelpButton('name', 'preusename', 'report_evidencereporter');
        $this->add_action_buttons(false, $str('preusestart'));
    }
}
