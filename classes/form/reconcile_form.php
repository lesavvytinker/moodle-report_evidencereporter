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
 * Form: compare Moodle's unit results with a results file from the student management system.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reconcile_form extends \moodleform {
    /**
     * Definition.
     */
    protected function definition(): void {
        global $DB;
        $mform = $this->_form;
        $str = fn($k) => terms::str($k);
        $mform->addElement('filepicker', 'smsfile', $str('recfile'), null, ['accepted_types' => ['.csv', '.txt'],
            'maxbytes' => 0]);
        $mform->addRule('smsfile', null, 'required', null, 'client');
        $mform->addHelpButton('smsfile', 'recfile', 'report_evidencereporter');

        $categories = [0 => $str('recallcourses')] + \core_course_category::make_categories_list();
        $mform->addElement('autocomplete', 'categoryid', $str('reccategory'), $categories);
        $mform->addHelpButton('categoryid', 'reccategory', 'report_evidencereporter');

        $fields = [
            'idnumber' => get_string('idnumber'),
            'username' => get_string('username'),
            'email' => get_string('email'),
        ];
        foreach ($DB->get_records('user_info_field', null, 'sortorder', 'id, shortname, name') as $field) {
            $fields['profile_field_' . $field->shortname] = format_string($field->name);
        }
        $mform->addElement('select', 'matchfield', $str('recmatchfield'), $fields);
        $mform->addHelpButton('matchfield', 'recmatchfield', 'report_evidencereporter');

        $mform->addElement('header', 'columnshdr', $str('reccolumns'));
        $mform->setExpanded('columnshdr', false);
        $mform->addElement('static', 'columnsintro', '', $str('reccolumnsintro'));
        foreach (\report_evidencereporter\local\reconciliation::ROLES as $role) {
            $mform->addElement('text', 'heading_' . $role, $str('reccolumn_' . $role), ['size' => 30]);
            $mform->setType('heading_' . $role, PARAM_TEXT);
        }
        $this->add_action_buttons(false, $str('reccompare'));
    }
}
