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

namespace report_evidencereporter\local;

use cm_info;

/**
 * What a pre-use review looked at, as fingerprints, so a later change can be noticed.
 *
 * Four parts: the instructions the learner sees, how it's graded (grade type, scale, maximum and grade to pass), the
 * rubric or marking guide (the grading method and the form's content), and the competencies linked.
 * The tool's version is checked separately (a new version always needs a new review).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tool_fingerprint {
    /** @var string[] The parts, in the order they're listed. */
    public const PARTS = ['instructions', 'grade', 'gradingform', 'competencies', 'tasks'];

    /**
     * Fingerprints of each part as the tool is now.
     *
     * @param cm_info $cm
     * @return array part => SHA-256
     */
    public static function parts(cm_info $cm): array {
        return [
            'instructions' => self::hash(self::instructions($cm)),
            'grade' => self::hash(self::grade($cm)),
            'gradingform' => self::hash(self::gradingform($cm)),
            'competencies' => self::hash(self::competencies($cm)),
            'tasks' => self::hash(self::tasks($cm)),
        ];
    }

    /**
     * Parts that differ from the fingerprints kept with a pre-use review.
     *
     * @param cm_info $cm
     * @param array $reviewed part => SHA-256, as kept with the review
     * @return string[] Part names
     */
    public static function changed(cm_info $cm, array $reviewed): array {
        $now = self::parts($cm);
        // Reviewed before tasks could be mapped: there were none.
        $reviewed += ['tasks' => self::hash([])];
        $changed = [];
        foreach (self::PARTS as $part) {
            if (isset($reviewed[$part]) && $reviewed[$part] !== $now[$part]) {
                $changed[] = $part;
            }
        }
        return $changed;
    }

    /**
     * Parts as words, for messages and pages.
     *
     * @param string[] $parts
     * @return string e.g. "rubric or marking guide, grade to pass or scale"
     */
    public static function describe(array $parts): string {
        return implode(', ', array_map(fn($p) => get_string('toolpart_' . $p, 'report_evidencereporter'), $parts));
    }

    /**
     * An assignment's tasks and the competencies each one shows.
     *
     * @param cm_info $cm
     * @return array
     */
    private static function tasks(cm_info $cm): array {
        return $cm->modname !== 'assign' ? [] : array_values(array_map(function (\stdClass $task): array {
            sort($task->competencyids);
            return [$task->label, $task->competencyids];
        }, assignment_tasks::get((int) $cm->id)));
    }

    /**
     * Who last saved the rubric or marking guide, and when.
     *
     * @param cm_info $cm
     * @return \stdClass|null userid, time
     */
    public static function gradingform_saved(cm_info $cm): ?\stdClass {
        global $DB;
        $record = $DB->get_record_sql(
            "SELECT d.usermodified, d.timemodified
               FROM {grading_areas} a
               JOIN {grading_definitions} d ON d.areaid = a.id AND d.method = a.activemethod
              WHERE a.contextid = :contextid
           ORDER BY d.timemodified DESC",
            ['contextid' => $cm->context->id],
            IGNORE_MULTIPLE
        );
        return $record ? (object) ['userid' => (int) $record->usermodified, 'time' => (int) $record->timemodified] : null;
    }

    /**
     * SHA-256 of a value, as JSON.
     *
     * @param mixed $value
     * @return string
     */
    private static function hash($value): string {
        return hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The description, and the assignment's activity instructions.
     *
     * @param cm_info $cm
     * @return array
     */
    private static function instructions(cm_info $cm): array {
        global $DB;
        $instance = $DB->get_record($cm->modname, ['id' => $cm->instance]);
        if (!$instance) {
            return [];
        }
        $text = fn($value) => trim(preg_replace('/\s+/', ' ', (string) $value));
        return ['intro' => $text($instance->intro ?? ''), 'activity' => $text($instance->activity ?? '')];
    }

    /**
     * Grade type, scale, maximum and grade to pass of each of the activity's grade items.
     *
     * @param cm_info $cm
     * @return array
     */
    private static function grade(cm_info $cm): array {
        global $DB;
        $items = $DB->get_records(
            'grade_items',
            ['itemtype' => 'mod', 'itemmodule' => $cm->modname, 'iteminstance' => $cm->instance, 'courseid' => $cm->course],
            'itemnumber',
            'id, itemnumber, gradetype, grademax, grademin, gradepass, scaleid'
        );
        return array_values(array_map(fn($i) => [(int) $i->itemnumber, (int) $i->gradetype, (float) $i->grademax,
            (float) $i->grademin, (float) $i->gradepass, (int) $i->scaleid], $items));
    }

    /**
     * The grading method of each grading area, and the active form's content (rubric or marking guide), or when it was
     * last saved (other methods).
     *
     * @param cm_info $cm
     * @return array
     */
    private static function gradingform(cm_info $cm): array {
        global $DB;
        $result = [];
        $areas = $DB->get_records('grading_areas', ['contextid' => $cm->context->id], 'areaname');
        foreach ($areas as $area) {
            $entry = ['area' => $area->areaname, 'method' => (string) $area->activemethod];
            $definition = $area->activemethod ? $DB->get_record(
                'grading_definitions',
                ['areaid' => $area->id, 'method' => $area->activemethod]
            ) : null;
            if ($definition) {
                $entry['status'] = (int) $definition->status;
                $entry['name'] = (string) $definition->name;
                $entry['options'] = (string) $definition->options;
                if ($area->activemethod === 'rubric' && $DB->get_manager()->table_exists('gradingform_rubric_criteria')) {
                    $criteria = $DB->get_records('gradingform_rubric_criteria', ['definitionid' => $definition->id], 'sortorder');
                    $levels = $criteria ? $DB->get_records_list(
                        'gradingform_rubric_levels',
                        'criterionid',
                        array_keys($criteria),
                        'criterionid, score'
                    ) : [];
                    foreach ($criteria as $criterion) {
                        $entry['criteria'][] = [(string) $criterion->description, array_values(array_map(
                            fn($l) => [(float) $l->score, (string) $l->definition],
                            array_filter($levels, fn($l) => $l->criterionid == $criterion->id)
                        ))];
                    }
                } else if ($area->activemethod === 'guide' && $DB->get_manager()->table_exists('gradingform_guide_criteria')) {
                    $guide = $DB->get_records('gradingform_guide_criteria', ['definitionid' => $definition->id], 'sortorder');
                    foreach ($guide as $c) {
                        $entry['criteria'][] = [(string) $c->shortname, (string) $c->description,
                            (string) $c->descriptionmarkers, (float) $c->maxscore];
                    }
                } else {
                    $entry['saved'] = (int) $definition->timemodified;
                }
            }
            $result[] = $entry;
        }
        return $result;
    }

    /**
     * The competencies linked to the activity (not their completion rule, which isn't part of the tool).
     *
     * @param cm_info $cm
     * @return array
     */
    private static function competencies(cm_info $cm): array {
        global $DB;
        $links = $DB->get_records('competency_modulecomp', ['cmid' => $cm->id], 'competencyid', 'id, competencyid, ruleoutcome');
        return array_values(array_map(fn($l) => (int) $l->competencyid, $links));
    }
}
