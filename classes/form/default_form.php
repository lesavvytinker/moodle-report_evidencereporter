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

use report_evidencereporter\local\declaration_defaults;

/**
 * A default RA and LLN answer for a course or category: for everyone, or for one learner.
 *
 * Custom data: contextid, userid (0 for everyone, or the learner being edited), learners (userid => name, to pick
 * from when adding a learner's default; empty otherwise), action ('' on the main page, 'edit' by default), cancel.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class default_form extends \moodleform {
    /**
     * Definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $learners = $this->_customdata['learners'] ?? [];

        $mform->addElement('hidden', 'contextid', $this->_customdata['contextid']);
        $mform->setType('contextid', PARAM_INT);
        // The default for everyone is saved on the main page; a learner's on the edit page.
        $mform->addElement('hidden', 'action', $this->_customdata['action'] ?? 'edit');
        $mform->setType('action', PARAM_ALPHA);

        if ($learners) {
            $mform->addElement(
                'autocomplete',
                'userid',
                get_string('ddeflearner', 'report_evidencereporter'),
                $learners,
                ['noselectionstring' => get_string('ddefpicklearner', 'report_evidencereporter')]
            );
            $mform->addRule('userid', null, 'required');
        } else {
            $mform->addElement('hidden', 'userid', $this->_customdata['userid']);
        }
        $mform->setType('userid', PARAM_INT);

        $mform->addElement('select', 'ra', get_string('declra', 'report_evidencereporter'), [
            '' => get_string('ddefnotset', 'report_evidencereporter'),
            '0' => \report_evidencereporter\local\declarations::ra_none_text(),
            '1' => get_string('ddefrayes', 'report_evidencereporter'),
        ]);
        $mform->addElement(
            'textarea',
            'radetails',
            get_string('declradetails', 'report_evidencereporter'),
            ['rows' => 2, 'cols' => 60]
        );
        $mform->setType('radetails', PARAM_TEXT);
        $mform->hideIf('radetails', 'ra', 'neq', '1');

        $mform->addElement('select', 'lln', get_string('decllln', 'report_evidencereporter'), [
            '' => get_string('ddefnotset', 'report_evidencereporter'),
            '0' => \report_evidencereporter\local\declarations::lln_none_text(),
            '1' => get_string('ddefllnyes', 'report_evidencereporter'),
        ]);
        $mform->addElement(
            'textarea',
            'llndetails',
            get_string('declllndetails', 'report_evidencereporter'),
            ['rows' => 2, 'cols' => 60]
        );
        $mform->setType('llndetails', PARAM_TEXT);
        $mform->hideIf('llndetails', 'lln', 'neq', '1');

        $mform->addElement('textarea', 'basis', get_string('ddefbasis', 'report_evidencereporter'), ['rows' => 2, 'cols' => 60]);
        $mform->setType('basis', PARAM_TEXT);
        $mform->addHelpButton('basis', 'ddefbasis', 'report_evidencereporter');

        $this->add_action_buttons(!empty($this->_customdata['cancel']), get_string('savechanges'));
    }

    /**
     * Validation.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $errors += declaration_defaults::validate(self::to_values($data));
        if (!empty($this->_customdata['learners']) && empty($data['userid'])) {
            $errors['userid'] = get_string('required');
        }
        return $errors;
    }

    /**
     * Form data as values for {@see declaration_defaults::save()}.
     *
     * @param array|\stdClass $data
     * @return array
     */
    public static function to_values($data): array {
        $data = (array) $data;
        $value = fn($v) => ($v === '' || $v === null) ? null : (int) $v;
        return [
            'ra' => $value($data['ra'] ?? null),
            'radetails' => (string) ($data['radetails'] ?? ''),
            'lln' => $value($data['lln'] ?? null),
            'llndetails' => (string) ($data['llndetails'] ?? ''),
            'basis' => (string) ($data['basis'] ?? ''),
        ];
    }

    /**
     * A saved default as form data.
     *
     * @param \stdClass|null $record
     * @return array
     */
    public static function from_record(?\stdClass $record): array {
        if (!$record) {
            return ['ra' => '', 'radetails' => '', 'lln' => '', 'llndetails' => '', 'basis' => ''];
        }
        return [
            'ra' => $record->ra === null ? '' : (string) (int) $record->ra,
            'radetails' => (string) $record->radetails,
            'lln' => $record->lln === null ? '' : (string) (int) $record->lln,
            'llndetails' => (string) $record->llndetails,
            'basis' => (string) $record->basis,
        ];
    }
}
