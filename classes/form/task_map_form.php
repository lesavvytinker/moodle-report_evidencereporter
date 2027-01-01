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

use report_evidencereporter\local\assignment_tasks;
use report_evidencereporter\local\terms;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form: an assignment's tasks, and the competencies each one shows.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class task_map_form extends \moodleform {
    /**
     * Form definition: for each task a name, its place in the order and a competency picker.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $mform->addElement('hidden', 'cmid');
        $mform->setType('cmid', PARAM_INT);

        $count = max(1, (int) $this->_customdata['count']);
        // Room in the order list for tasks added on the page.
        $places = [];
        for ($i = 1; $i <= max($count, optional_param('tasks', 0, PARAM_INT)) + 1; $i++) {
            $places[$i] = $i;
        }
        $repeat = [
            $mform->createElement('header', 'taskheader', $str('taskheading', '{no}')),
            $mform->createElement('hidden', 'taskid', 0),
            $mform->createElement('text', 'taskheading', $str('tasklabel'), ['size' => 20, 'maxlength' => 50]),
            $mform->createElement('text', 'taskname', $str('taskname'), ['size' => 50, 'maxlength' => 255]),
            $mform->createElement(
                'autocomplete',
                'taskcomps',
                $str('taskcompetencies'),
                $this->_customdata['options'],
                ['multiple' => true, 'noselectionstring' => $str('clmapnone')]
            ),
            $mform->createElement('select', 'taskplace', $str('taskplace'), $places),
            $mform->createElement('submit', 'taskdelete', $str('taskdelete'), [], false),
        ];
        $repeats = $this->repeat_elements(
            $repeat,
            $count,
            [
                'taskid' => ['type' => PARAM_INT],
                'taskheading' => ['type' => PARAM_TEXT, 'helpbutton' => ['tasklabel', 'report_evidencereporter']],
                'taskname' => ['type' => PARAM_TEXT],
                'taskcomps' => ['type' => PARAM_INT],
                'taskplace' => ['type' => PARAM_INT, 'default' => '{no}'],
                'taskheader' => ['expanded' => true],
            ],
            'tasks',
            'taskadd',
            1,
            $str('taskadd'),
            true,
            'taskdelete'
        );
        $mform->closeHeaderBefore('taskadd');
        // Suggest a label for each new task, carrying on from the one before, and head each section with its label.
        $entered = optional_param_array('taskheading', [], PARAM_TEXT);
        $names = optional_param_array('taskname', [], PARAM_TEXT);
        $previous = '';
        for ($i = 0; $i < $repeats; $i++) {
            if (!$mform->elementExists("taskheading[{$i}]")) {
                continue;
            }
            $task = $this->_customdata['tasks'][$i] ?? null;
            $suggested = $task ? $task->heading : assignment_tasks::next_heading($previous, $i + 1);
            $mform->setDefault("taskheading[{$i}]", $suggested);
            $previous = trim($entered[$i] ?? $suggested);
            $name = trim($names[$i] ?? ($task ? $task->name : ''));
            $mform->getElement("taskheader[{$i}]")->setText(s($previous . ($name !== '' ? ': ' . $name : '')));
        }
        $this->add_action_buttons(true, $str('clmapsave'));
    }

    /**
     * Two tasks can't have the same label: the matrix and the assessor guide show tasks by it.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $seen = [];
        foreach ($data['taskheading'] ?? [] as $i => $heading) {
            $heading = \core_text::strtolower(trim($heading));
            if ($heading !== '' && isset($seen[$heading])) {
                $errors["taskheading[{$i}]"] = terms::str('tasklabelused');
            }
            $seen[$heading] = true;
        }
        return $errors;
    }

    /**
     * The tasks as entered, in the order chosen: a task moved to a place goes in front of the one that was there.
     *
     * @param \stdClass $data From get_data()
     * @return array[] id, heading ('' where it's just "Task" and its number, so it follows the order), name,
     *     competencyids; for {@see assignment_tasks::save()}
     */
    public static function rows(\stdClass $data): array {
        $rows = [];
        foreach (array_keys((array) ($data->taskname ?? [])) as $position => $i) {
            $heading = trim((string) ($data->taskheading[$i] ?? ''));
            $automatic = [assignment_tasks::number_label($i + 1), assignment_tasks::number_label($position + 1)];
            $rows[] = ['id' => (int) ($data->taskid[$i] ?? 0), 'heading' => in_array($heading, $automatic, true) ? '' : $heading,
                'name' => (string) $data->taskname[$i],
                'competencyids' => array_map('intval', (array) ($data->taskcomps[$i] ?? [])),
                'number' => $i + 1, 'to' => (int) ($data->taskplace[$i] ?? $i + 1)];
        }
        // Tasks whose place wasn't changed stay in order; each moved one is then put where it was asked for.
        $moved = array_filter($rows, fn($row) => $row['to'] !== $row['number']);
        $result = array_values(array_filter($rows, fn($row) => $row['to'] === $row['number']));
        usort($moved, fn($a, $b) => $a['to'] <=> $b['to']);
        foreach ($moved as $row) {
            array_splice($result, $row['to'] - 1, 0, [$row]);
        }
        return array_map(fn($row) => array_diff_key($row, ['number' => 1, 'to' => 1]), $result);
    }
}
