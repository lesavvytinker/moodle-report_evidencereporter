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
 * Form: choose a framework and upload a framework CSV, to preview what would be added.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class framework_add_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $mform->addElement('static', 'intro', '', $str('fwadd_intro'));
        $mform->addElement('select', 'framework', $str('fwadd_framework'), $this->_customdata['frameworks']);
        $mform->addRule('framework', null, 'required', null, 'client');
        $mform->addElement(
            'filepicker',
            'csvfile',
            $str('fwadd_file'),
            null,
            ['accepted_types' => ['.csv', '.txt'], 'maxbytes' => 10 * 1024 * 1024]
        );
        $mform->addRule('csvfile', null, 'required', null, 'client');
        $mform->addHelpButton('csvfile', 'fwadd_file', 'report_evidencereporter');
        $this->add_action_buttons(false, $str('fwadd_preview'));
    }
}
