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
 * Form: map each checklist item to the competencies it shows.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class checklist_map_form extends \moodleform {
    /**
     * Form definition: a competency picker for each item, under the checklist's own headings.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $mform->addElement('hidden', 'cmid');
        $mform->setType('cmid', PARAM_INT);
        $options = $this->_customdata['options'];
        foreach ($this->_customdata['items'] as $item) {
            if ($item->isheading) {
                $mform->addElement('html', \html_writer::tag('h4', s($item->text), ['class' => 'mt-4 mb-2']));
                continue;
            }
            $mform->addElement('autocomplete', 'item_' . $item->id, $str('clmapitem', (object) ['number' => $item->number,
                'text' => $item->text]), $options, ['multiple' => true, 'noselectionstring' => $str('clmapnone')]);
            $mform->setType('item_' . $item->id, PARAM_INT);
        }
        $this->add_action_buttons(true, $str('clmapsave'));
    }
}
