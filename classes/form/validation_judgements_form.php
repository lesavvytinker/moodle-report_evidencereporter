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
 * Form: the validators' judgement of each sampled judgement, and the overall summary.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_judgements_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', 'judge');
        $mform->setType('action', PARAM_ALPHA);

        $options = ['' => $str('validationjudgementnone')];
        foreach (\report_evidencereporter\local\validation::JUDGEMENT_OPTIONS as $option) {
            $options[$option] = $str('validationjudgement_' . $option);
        }
        foreach ($this->_customdata['items'] ?? [] as $itemid => $label) {
            $mform->addElement('header', 'item' . $itemid, $label['title']);
            $mform->setExpanded('item' . $itemid, true);
            $mform->addElement('static', 'links' . $itemid, '', $label['details']);
            $mform->addElement('select', 'judgement[' . $itemid . ']', $str('validationjudgement'), $options);
            $mform->addElement('textarea', 'notes[' . $itemid . ']', $str('validationnotes'), ['rows' => 2, 'cols' => 70]);
            $mform->setType('notes[' . $itemid . ']', PARAM_TEXT);
        }
        $mform->addElement('header', 'summaryheader', $str('validationsummary'));
        $mform->addElement('textarea', 'summary', $str('validationsummary'), ['rows' => 4, 'cols' => 70]);
        $mform->setType('summary', PARAM_TEXT);
        $mform->addHelpButton('summary', terms::help('validationsummary'), 'report_evidencereporter');
        $this->add_action_buttons(false, $str('validationsavejudgements'));
    }
}
