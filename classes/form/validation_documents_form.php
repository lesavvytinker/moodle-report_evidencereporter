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
 * Form: a validation's supporting documents (all of them, for whoever records it; or files to add, for a validator).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_documents_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $add = !empty($this->_customdata['add']);
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', $add ? 'adddocuments' : 'documents');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement(
            'filemanager',
            'documents',
            $str($add ? 'vdocsaddfiles' : 'vdocs'),
            null,
            \report_evidencereporter\local\validation_documents::options()
        );
        $mform->addHelpButton('documents', terms::help('vdocs'), 'report_evidencereporter');
        $this->add_action_buttons(false, $str($add ? 'vdocsadd' : 'vdocssave'));
    }
}
