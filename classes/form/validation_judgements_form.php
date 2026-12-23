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
        $judgements = $this->_customdata['judgements'] ?? [];
        foreach ($this->_customdata['items'] ?? [] as $itemid => $label) {
            $j = $judgements[$itemid] ?? null;
            $mform->addElement('header', 'item' . $itemid, $label['title']);
            $mform->setExpanded('item' . $itemid, true);
            $mform->addElement('static', 'links' . $itemid, '', $label['details']);
            $mform->addElement('select', 'judgement[' . $itemid . ']', $str('validationjudgement'), $options);
            $mform->addElement('textarea', 'notes[' . $itemid . ']', $str('validationnotes'), ['rows' => 2, 'cols' => 70]);
            $mform->setType('notes[' . $itemid . ']', PARAM_TEXT);
            $mform->setDefault('judgement[' . $itemid . ']', $j ? (string) $j->judgement : '');
            $mform->setDefault('notes[' . $itemid . ']', $j ? (string) $j->notes : '');
            // What this person saw, so saving doesn't undo what another validator has entered since.
            $mform->addElement('hidden', 'seen[' . $itemid . ']', self::mark(
                $j ? (string) $j->judgement : '',
                $j ? (string) $j->notes : ''
            ));
            $mform->setType('seen[' . $itemid . ']', PARAM_ALPHANUM);
        }
        if (empty($this->_customdata['nosummary'])) {
            $mform->addElement('header', 'summaryheader', $str('validationsummary'));
            $mform->addElement('textarea', 'summary', $str('validationsummary'), ['rows' => 4, 'cols' => 70]);
            $mform->setType('summary', PARAM_TEXT);
            $mform->addHelpButton('summary', terms::help('validationsummary'), 'report_evidencereporter');
        } else {
            $mform->closeHeaderBefore('submitbutton');
        }
        $this->add_action_buttons(false, $str('validationsavejudgements'));
    }

    /**
     * A judgement and its notes, shortened to compare.
     *
     * @param string $judgement
     * @param string $notes
     * @return string
     */
    private static function mark(string $judgement, string $notes): string {
        return sha1($judgement . '|' . trim(str_replace("\r\n", "\n", $notes)));
    }

    /**
     * Save the judgements this person changed. Ones they left as they were are skipped, so two validators working at the
     * same time don't undo each other's.
     *
     * @param int $validationid
     * @param \stdClass $data Submitted form data
     */
    public function save(int $validationid, \stdClass $data): void {
        foreach (array_keys($this->_customdata['items'] ?? []) as $itemid) {
            $judgement = (string) ($data->judgement[$itemid] ?? '');
            $notes = trim((string) ($data->notes[$itemid] ?? ''));
            if (self::mark($judgement, $notes) === (string) ($data->seen[$itemid] ?? '')) {
                continue;
            }
            \report_evidencereporter\local\validation::set_judgement($validationid, (int) $itemid, $judgement, $notes);
        }
    }
}
