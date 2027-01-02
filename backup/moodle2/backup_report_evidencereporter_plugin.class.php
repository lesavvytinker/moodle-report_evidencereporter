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

/**
 * Backs up Evidence Reporter's settings for an activity, with the activity: its assessment tool details, where it came
 * from (so its pre-use review carries over), its checklist item mappings, and (for a Feedback activity) the assessment
 * it asks about; and for a course, its RA and LLN default for everyone. No learner
 * data: RA and LLN, learners' own defaults, adjustments and attempt history stay with the course they were recorded in.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_report_evidencereporter_plugin extends backup_plugin {
    /**
     * The activity's settings.
     *
     * @return backup_plugin_element
     */
    protected function define_module_plugin_structure() {
        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);

        $tool = new backup_nested_element('tool', ['id'], ['toolversion', 'reviewdate', 'reviewedby', 'conditions',
            'resources', 'instructions', 'adjustments', 'individual', 'timemodified']);
        $wrapper->add_child($tool);
        $tool->set_source_table('report_evidencereporter_tool', ['cmid' => backup::VAR_MODID]);

        // Where this activity came from: itself, and the activity whose pre-use review it already carries, if any.
        $origin = new backup_nested_element('origin', ['id'], ['sourcecmid', 'origincmid']);
        $wrapper->add_child($origin);
        $origin->set_source_sql(
            'SELECT cm.id, cm.id AS sourcecmid, COALESCE(o.origincmid, 0) AS origincmid
               FROM {course_modules} cm
          LEFT JOIN {report_evidencereporter_orig} o ON o.cmid = cm.id
              WHERE cm.id = ?',
            [backup::VAR_MODID]
        );

        // Checklist items mapped to competencies.
        $clmaps = new backup_nested_element('clmaps');
        $clmap = new backup_nested_element('clmap', ['id'], ['itemid', 'competencyid']);
        $wrapper->add_child($clmaps);
        $clmaps->add_child($clmap);
        $clmap->set_source_table('report_evidencereporter_clmap', ['cmid' => backup::VAR_MODID]);

        // An assignment's tasks and the competencies each one shows (by ID number too, for restoring on another site).
        $tasks = new backup_nested_element('tasks');
        $task = new backup_nested_element('task', ['id'], ['heading', 'name', 'sortorder']);
        $taskmaps = new backup_nested_element('taskmaps');
        $taskmap = new backup_nested_element('taskmap', ['id'], ['idnumber', 'frameworkidnumber']);
        $wrapper->add_child($tasks);
        $tasks->add_child($task);
        $task->add_child($taskmaps);
        $taskmaps->add_child($taskmap);
        $task->set_source_table('report_evidencereporter_task', ['cmid' => backup::VAR_MODID], 'sortorder, id');
        $taskmap->set_source_sql(
            'SELECT m.id, c.idnumber, f.idnumber AS frameworkidnumber
               FROM {report_evidencereporter_tkmap} m
               JOIN {competency} c ON c.id = m.competencyid
               JOIN {competency_framework} f ON f.id = c.competencyframeworkid
              WHERE m.taskid = ?
           ORDER BY m.id',
            [backup::VAR_PARENTID]
        );

        $feedbackfor = new backup_nested_element('feedbackfor', ['id'], ['assesscmid']);
        $wrapper->add_child($feedbackfor);
        $feedbackfor->set_source_table('report_evidencereporter_fbk', ['cmid' => backup::VAR_MODID]);

        return $plugin;
    }

    /**
     * The course's RA and LLN default for everyone (a setting, not learner data).
     *
     * @return backup_plugin_element
     */
    protected function define_course_plugin_structure() {
        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);

        $default = new backup_nested_element('ddef', ['id'], ['ra', 'radetails', 'lln', 'llndetails', 'basis',
            'timemodified']);
        $wrapper->add_child($default);
        $default->set_source_sql(
            'SELECT * FROM {report_evidencereporter_ddef} WHERE contextid = ? AND userid = 0',
            [backup::VAR_CONTEXTID]
        );

        return $plugin;
    }
}
