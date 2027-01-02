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
 * Restores Evidence Reporter's settings for an activity (see backup_report_evidencereporter_plugin): its assessment
 * tool details, and the assessment a Feedback activity asks about (pointed at the restored copy of that assessment, or
 * dropped if it wasn't restored).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_report_evidencereporter_plugin extends restore_plugin {
    /**
     * The paths to restore.
     *
     * @return restore_path_element[]
     */
    protected function define_module_plugin_structure() {
        return [
            new restore_path_element('evidencereporter_tool', $this->get_pathfor('/tool')),
            new restore_path_element('evidencereporter_feedbackfor', $this->get_pathfor('/feedbackfor')),
            new restore_path_element('evidencereporter_origin', $this->get_pathfor('/origin')),
            new restore_path_element('evidencereporter_clmap', $this->get_pathfor('/clmaps/clmap')),
            new restore_path_element('evidencereporter_task', $this->get_pathfor('/tasks/task')),
            new restore_path_element('evidencereporter_taskmap', $this->get_pathfor('/tasks/task/taskmaps/taskmap')),
        ];
    }

    /**
     * The course's RA and LLN default for everyone.
     *
     * @return restore_path_element[]
     */
    protected function define_course_plugin_structure() {
        return [new restore_path_element('evidencereporter_ddef', $this->get_pathfor('/ddef'))];
    }

    /**
     * The course's default for everyone: onto the restored course (unless it already has one, when restoring into it),
     * recorded as set by whoever restored it, with the original basis.
     *
     * @param array|stdClass $data
     */
    public function process_evidencereporter_ddef($data) {
        global $DB, $USER;
        $data = (object) $data;
        $contextid = (int) \context_course::instance($this->task->get_courseid())->id;
        if ($DB->record_exists('report_evidencereporter_ddef', ['contextid' => $contextid, 'userid' => 0])) {
            return;
        }
        $now = time();
        $DB->insert_record('report_evidencereporter_ddef', [
            'contextid' => $contextid,
            'userid' => 0,
            'ra' => $data->ra === null || $data->ra === '' ? null : (int) $data->ra,
            'radetails' => (string) $data->radetails,
            'lln' => $data->lln === null || $data->lln === '' ? null : (int) $data->lln,
            'llndetails' => (string) $data->llndetails,
            'basis' => (string) $data->basis,
            'usermodified' => (int) $USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        \report_evidencereporter\local\declaration_defaults::reset_cache();
    }

    /**
     * Assessment tool details: onto the restored activity (unless it already has some, when restoring into it).
     *
     * @param array|stdClass $data
     */
    public function process_evidencereporter_tool($data) {
        global $DB;
        $data = (object) $data;
        $cmid = (int) $this->task->get_moduleid();
        if ($DB->record_exists('report_evidencereporter_tool', ['cmid' => $cmid])) {
            return;
        }
        unset($data->id);
        $data->cmid = $cmid;
        $DB->insert_record('report_evidencereporter_tool', $data);
    }

    /**
     * The assessment a Feedback activity asks about: kept as the original's id until everything is restored.
     *
     * @param array|stdClass $data
     */
    public function process_evidencereporter_feedbackfor($data) {
        global $DB;
        $data = (object) $data;
        $cmid = (int) $this->task->get_moduleid();
        $DB->delete_records('report_evidencereporter_fbk', ['cmid' => $cmid]);
        $DB->insert_record('report_evidencereporter_fbk', ['cmid' => $cmid, 'assesscmid' => (int) $data->assesscmid]);
    }

    /**
     * Where the activity came from. On the same site, the restored copy carries the pre-use review of the activity it
     * was copied from (or the one that activity already carried), checked against the copy's own instructions, grade,
     * rubric and competencies, so an unchanged tool stays reviewed after rollover and a changed one is flagged.
     *
     * @param array|stdClass $data
     */
    public function process_evidencereporter_origin($data) {
        global $DB;
        if (!$this->task->is_samesite()) {
            return;
        }
        $data = (object) $data;
        $cmid = (int) $this->task->get_moduleid();
        $sourcecmid = (int) $data->sourcecmid;
        if (!$sourcecmid || $sourcecmid === $cmid || $DB->record_exists('report_evidencereporter_orig', ['cmid' => $cmid])) {
            return;
        }
        $reviewed = $DB->record_exists('report_evidencereporter_val', ['type' => 'pre', 'cmid' => $sourcecmid,
            'status' => 'final']);
        $DB->insert_record('report_evidencereporter_orig', [
            'cmid' => $cmid,
            'sourcecmid' => $sourcecmid,
            'origincmid' => $reviewed || !(int) $data->origincmid ? $sourcecmid : (int) $data->origincmid,
            'timecreated' => time(),
        ]);
    }

    /**
     * Checklist item mappings: kept with the original item IDs until the checklist's items are restored.
     *
     * @param array|stdClass $data
     */
    public function process_evidencereporter_clmap($data) {
        global $DB, $USER;
        $data = (object) $data;
        $now = time();
        $DB->insert_record('report_evidencereporter_clmap', [
            'cmid' => (int) $this->task->get_moduleid(),
            'itemid' => -(int) $data->itemid,
            'competencyid' => (int) $data->competencyid,
            'usermodified' => (int) $USER->id,
            'timecreated' => $now,
        ]);
    }

    /**
     * An assignment's task.
     *
     * @param array|stdClass $data
     */
    public function process_evidencereporter_task($data) {
        global $DB, $USER;
        $data = (object) $data;
        $now = time();
        $newid = $DB->insert_record('report_evidencereporter_task', [
            'cmid' => (int) $this->task->get_moduleid(),
            'heading' => (string) ($data->heading ?? ''),
            'name' => (string) $data->name,
            'sortorder' => (int) $data->sortorder,
            'usermodified' => (int) $USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $this->set_mapping('evidencereporter_task', $data->id, $newid);
    }

    /**
     * A competency a task shows: found by ID number, as Moodle does for the assignment's own links.
     *
     * @param array|stdClass $data
     */
    public function process_evidencereporter_taskmap($data) {
        global $DB, $USER;
        $data = (object) $data;
        $taskid = (int) $this->get_new_parentid('evidencereporter_task');
        $competencyid = (int) $DB->get_field_sql(
            'SELECT c.id
               FROM {competency} c
               JOIN {competency_framework} f ON f.id = c.competencyframeworkid
              WHERE c.idnumber = ? AND f.idnumber = ?',
            [$data->idnumber, $data->frameworkidnumber]
        );
        if ($taskid && $competencyid) {
            $DB->insert_record('report_evidencereporter_tkmap', ['taskid' => $taskid, 'competencyid' => $competencyid,
                'usermodified' => (int) $USER->id, 'timecreated' => time()]);
        }
    }

    /**
     * Once the whole course is restored: point checklist mappings at the restored items (dropping any whose item or
     * competency isn't here), and the survey at the restored copy of its assessment.
     */
    public function after_restore_module() {
        global $DB;
        $cmid = (int) $this->task->get_moduleid();
        foreach ($DB->get_records_select('report_evidencereporter_clmap', 'cmid = ? AND itemid < 0', [$cmid]) as $map) {
            $itemid = (int) $this->get_mappingid('checklist_item', -(int) $map->itemid);
            if (
                $itemid && $DB->record_exists('competency', ['id' => $map->competencyid])
                && !$DB->record_exists('report_evidencereporter_clmap', ['cmid' => $cmid, 'itemid' => $itemid,
                    'competencyid' => $map->competencyid])
            ) {
                $DB->set_field('report_evidencereporter_clmap', 'itemid', $itemid, ['id' => $map->id]);
            } else {
                $DB->delete_records('report_evidencereporter_clmap', ['id' => $map->id]);
            }
        }
        $record = $DB->get_record('report_evidencereporter_fbk', ['cmid' => $cmid]);
        if (!$record) {
            return;
        }
        $restored = $this->get_mappingid('course_module', (int) $record->assesscmid);
        if ($restored) {
            $DB->set_field('report_evidencereporter_fbk', 'assesscmid', $restored, ['id' => $record->id]);
        } else if (
            (int) $this->task->get_courseid() !== (int) $DB->get_field(
                'course_modules',
                'course',
                ['id' => $record->assesscmid]
            )
        ) {
            // The assessment wasn't restored, and isn't in this course: forget it (Restrict access can still link it).
            $DB->delete_records('report_evidencereporter_fbk', ['id' => $record->id]);
        }
    }
}
