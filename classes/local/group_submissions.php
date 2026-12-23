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

use stdClass;

/**
 * Group assignments ("Students submit in groups"): Moodle keeps the work against the group, not each learner, so this
 * finds the group's submission for a learner's attempt, with the group's and grouping's names and who was in it.
 *
 * Moodle doesn't record who was in the group when it submitted, only who is in it now. A learner who joined after the
 * work was submitted, or whose group's submission can't be found, is flagged so a person can check.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class group_submissions {
    /** @var array Details found in this request, by activity, learner and attempt. */
    private static array $details = [];
    /** @var array cmid => \assign, or null when it isn't a group assignment. */
    private static array $assigns = [];

    /**
     * Forget what was found (long-running tasks and tests).
     */
    public static function reset_cache(): void {
        self::$details = [];
        self::$assigns = [];
    }

    /**
     * The assignment, when learners submit in groups.
     *
     * @param int $cmid
     * @return \assign|null
     */
    private static function get_assign(int $cmid): ?\assign {
        global $CFG, $DB;
        if (!array_key_exists($cmid, self::$assigns)) {
            self::$assigns[$cmid] = null;
            $isgroup = $DB->record_exists_sql(
                "SELECT 1
                   FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
                   JOIN {assign} a ON a.id = cm.instance
                  WHERE cm.id = ? AND a.teamsubmission = 1",
                [$cmid]
            );
            if ($isgroup) {
                require_once($CFG->dirroot . '/mod/assign/locallib.php');
                [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'assign');
                self::$assigns[$cmid] = new \assign(\context_module::instance($cmid), $cm, $course);
            }
        }
        return self::$assigns[$cmid];
    }

    /**
     * The group's submission for a learner's attempt.
     *
     * @param int $cmid
     * @param int $userid
     * @param int $attemptno From 1; 0 for the latest
     * @return stdClass|null Null when it isn't a group assignment, or: groupname, groupingname ('' when any group will
     *                       do), members (user records, without the learner), submission (record, or null when there's
     *                       none to be found), joinedlate (bool)
     */
    public static function get(int $cmid, int $userid, int $attemptno = 0): ?stdClass {
        global $DB;
        $key = "$cmid:$userid:$attemptno";
        if (array_key_exists($key, self::$details)) {
            return self::$details[$key];
        }
        $assign = self::get_assign($cmid);
        if (!$assign) {
            return self::$details[$key] = null;
        }
        $instance = $assign->get_instance();
        $group = $assign->get_submission_group($userid) ?: null;
        $submission = $assign->get_group_submission($userid, 0, false, $attemptno > 0 ? $attemptno - 1 : -1) ?: null;
        $joined = $group ? (int) $DB->get_field('groups_members', 'timeadded', ['groupid' => $group->id, 'userid' => $userid]) : 0;
        $context = \context_course::instance($instance->course);
        $grouping = $instance->teamsubmissiongroupingid
            ? $DB->get_field('groupings', 'name', ['id' => $instance->teamsubmissiongroupingid]) : '';
        return self::$details[$key] = (object) [
            'groupname' => $group ? format_string($group->name, true, ['context' => $context])
                : get_string('defaultteam', 'mod_assign'),
            'groupingname' => $grouping ? format_string($grouping, true, ['context' => $context]) : '',
            'members' => self::members($assign, $group ? (int) $group->id : 0, $userid),
            'submission' => $submission,
            'joinedlate' => $submission && $submission->status !== 'new' && $joined > (int) $submission->timemodified,
        ];
    }

    /**
     * The other learners in a group (including any whose enrolment has ended, not the staff).
     *
     * @param \assign $assign
     * @param int $groupid 0 for Moodle's default group: learners who aren't in one group, and submitted
     * @param int $userid The learner to leave out
     * @return stdClass[] User records, by name
     */
    private static function members(\assign $assign, int $groupid, int $userid): array {
        global $DB;
        if ($groupid) {
            $ids = $DB->get_fieldset_select('groups_members', 'userid', 'groupid = ?', [$groupid]);
        } else {
            $ids = array_filter($DB->get_fieldset_select(
                'assign_submission',
                'DISTINCT userid',
                "assignment = ? AND groupid = 0 AND userid > 0 AND status = 'submitted'",
                [$assign->get_instance()->id]
            ), fn($id) => !$assign->get_submission_group($id));
        }
        $ids = array_filter($ids, fn($id) => (int) $id !== $userid
            && has_capability('mod/assign:submit', $assign->get_context(), $id, false)
            && !has_capability('mod/assign:grade', $assign->get_context(), $id, false));
        return $ids ? $DB->get_records_list('user', 'id', $ids, 'lastname, firstname, id') : [];
    }

    /**
     * "Group 1 (Project groups)", or just the group when the assignment doesn't use a grouping.
     *
     * @param stdClass $details From {@see self::get()}
     * @param identity|null $identity Redaction
     * @return string
     */
    public static function label(stdClass $details, ?identity $identity = null): string {
        $label = $details->groupname . ($details->groupingname !== '' ? ' (' . $details->groupingname . ')' : '');
        return $identity ? $identity->text($label) : $label;
    }

    /**
     * Names of the other learners in the group; their references when names are redacted.
     *
     * @param stdClass $details From {@see self::get()}
     * @param identity|null $identity Redaction
     * @return string
     */
    public static function members_text(stdClass $details, ?identity $identity = null): string {
        $flags = $identity ? $identity->get_flags() : [];
        $viewfullnames = has_capability('moodle/site:viewfullnames', \context_system::instance());
        return implode(', ', array_map(
            fn($user) => !empty($flags['redactname']) ? (new identity($user))->reference() : fullname($user, $viewfullnames),
            $details->members
        ));
    }

    /**
     * Something for a person to check about the group's submission.
     *
     * @param stdClass $details From {@see self::get()}
     * @return string '' when there's nothing
     */
    public static function warning(stdClass $details): string {
        if (!$details->submission) {
            return get_string('groupsubmissionmissing', 'report_evidencereporter');
        }
        return $details->joinedlate ? get_string('groupjoinedlate', 'report_evidencereporter') : '';
    }

    /**
     * How each learner's own contribution to a group assignment is judged: a note in the tool details, or another
     * assessment of the same unit that each learner does individually (a checklist, quiz or assignment, for example).
     *
     * @param \cm_info $cm
     * @return stdClass|null Null when it isn't a group assignment, or: note, units (label => names of the individual
     *                       assessments), missing (labels of units with none), ok (bool)
     */
    public static function individual_evidence(\cm_info $cm): ?stdClass {
        global $DB;
        if (!self::get_assign((int) $cm->id)) {
            return null;
        }
        $note = tool_details::get((int) $cm->id)->individual;
        $links = $DB->get_records_sql(
            "SELECT mc.id, mc.cmid, c.id AS competencyid, c.path, a.teamsubmission
               FROM {competency_modulecomp} mc
               JOIN {course_modules} cm ON cm.id = mc.cmid
               JOIN {modules} m ON m.id = cm.module
               JOIN {competency} c ON c.id = mc.competencyid
          LEFT JOIN {assign} a ON a.id = cm.instance AND m.name = 'assign'
              WHERE cm.course = :courseid AND cm.deletioninprogress = 0",
            ['courseid' => $cm->course]
        );
        $modinfo = get_fast_modinfo($cm->course);
        $tools = tool_details::get_modnames();
        $result = (object) ['note' => tool_details::is_example($note) ? '' : trim($note), 'units' => [], 'missing' => []];
        foreach (marking::get_units((int) $cm->course) as $unit) {
            $here = array_filter($links, fn($l) => (int) $l->competencyid === (int) $unit->id
                || str_contains($l->path, '/' . $unit->id . '/'));
            if (!in_array((int) $cm->id, array_map(fn($l) => (int) $l->cmid, $here), true)) {
                continue;
            }
            $names = [];
            foreach ($here as $link) {
                $other = $modinfo->cms[$link->cmid] ?? null;
                if ($other && empty($link->teamsubmission) && in_array($other->modname, $tools, true)) {
                    $names[(int) $other->id] = $other->get_formatted_name();
                }
            }
            $result->units[$unit->label] = array_values($names);
            if (!$names) {
                $result->missing[] = $unit->label;
            }
        }
        $result->ok = $result->note !== '' || ($result->units && !$result->missing);
        return $result;
    }

    /**
     * Redacting a learner's documents: also redact the learners they submitted with, whose names can be in the group's
     * work and feedback.
     *
     * @param identity $identity
     * @param int $userid
     * @param int[] $cmids The assessments the document covers
     */
    public static function redact_members(identity $identity, int $userid, array $cmids): void {
        if (!$identity->is_redacted()) {
            return;
        }
        foreach (array_unique($cmids) as $cmid) {
            $details = self::get((int) $cmid, $userid);
            if ($details) {
                $identity->also($details->members);
            }
        }
    }
}
