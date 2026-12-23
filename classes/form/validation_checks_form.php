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
 * Form: a pre-use review's answer to each check of the tool, with the tool's facts shown beside each, and the overall
 * summary.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_checks_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', $this->_customdata['action'] ?? 'checks');
        $mform->setType('action', PARAM_ALPHA);

        $options = ['' => $str('preuseresponsenone')];
        foreach (\report_evidencereporter\local\tool_review::RESPONSES as $response) {
            $options[$response] = $str('preuseresponse_' . $response);
        }
        foreach ($this->_customdata['checks'] ?? [] as $check => $factshtml) {
            $mform->addElement('header', 'check' . $check, $str('preusecheck_' . $check));
            $mform->setExpanded('check' . $check, true);
            $mform->addElement('static', 'prompt' . $check, '', \html_writer::tag('p', $str('preusecheck_' . $check . '_desc'))
                . $factshtml);
            $mform->addElement('select', 'response[' . $check . ']', $str('preuseresponse'), $options);
            $mform->addElement('textarea', 'notes[' . $check . ']', $str('validationnotes'), ['rows' => 2, 'cols' => 70]);
            $mform->setType('notes[' . $check . ']', PARAM_TEXT);
        }
        if (empty($this->_customdata['nosummary'])) {
            $mform->addElement('header', 'summaryheader', $str('validationsummary'));
            $mform->addElement('textarea', 'summary', $str('validationsummary'), ['rows' => 4, 'cols' => 70]);
            $mform->setType('summary', PARAM_TEXT);
        }
        $this->add_action_buttons(false, $str('preusesavechecks'));
    }
}
