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
 * Form: upload the sample register a validator filled in, to preview before importing their findings.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class findings_import_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', 'importfindings');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement('static', 'importhelp', '', $str('importfindingsintro', (object) [
            'findings' => $str('samplefindings'), 'confirmed' => $str('sampleconfirmed')]));
        $mform->addElement(
            'filepicker',
            'register',
            $str('importfindingsfile'),
            null,
            ['accepted_types' => ['.csv', '.txt'], 'maxbytes' => 2 * 1024 * 1024]
        );
        $mform->addRule('register', null, 'required', null, 'client');
        $this->add_action_buttons(false, $str('importfindingspreview'));
    }
}
