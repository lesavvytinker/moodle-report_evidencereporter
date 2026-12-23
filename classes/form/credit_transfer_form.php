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
 * Form: record a credit transfer for a learner's units.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class credit_transfer_form extends \moodleform {
    /**
     * Definition. Custom data: courseid, learners (id => name), units (id => label).
     */
    protected function definition(): void {
        $mform = $this->_form;
        $str = fn($k) => terms::str($k);
        $mform->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('autocomplete', 'userid', $str('ctlearner'), ['' => ''] + $this->_customdata['learners']);
        $mform->addRule('userid', null, 'required', null, 'client');
        $mform->addElement('autocomplete', 'unitids', $str('ctunits'), $this->_customdata['units'], ['multiple' => true]);
        $mform->addRule('unitids', null, 'required', null, 'client');

        $mform->addElement('text', 'issuer', $str('ctissuer'), ['size' => 50]);
        $mform->setType('issuer', PARAM_TEXT);
        $mform->addRule('issuer', null, 'required', null, 'client');
        $mform->addHelpButton('issuer', terms::help('ctissuer'), 'report_evidencereporter');
        $mform->addElement('date_selector', 'achieved', $str('ctachieved'), ['optional' => true]);
        $options = [];
        foreach (\report_evidencereporter\local\credit_transfer::VERIFIED as $v) {
            $options[$v] = $str('ctverified_' . $v);
        }
        $mform->addElement('select', 'verified', $str('ctverified'), $options);
        $mform->addHelpButton('verified', terms::help('ctverified'), 'report_evidencereporter');
        $mform->addElement('textarea', 'note', $str('ctnote'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('note', PARAM_TEXT);
        $this->add_action_buttons(false, $str('ctgrant'));
    }
}
