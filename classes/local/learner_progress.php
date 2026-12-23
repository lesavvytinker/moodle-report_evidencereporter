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
 * A learner's own progress, as they may see it: each unit of a course with a plain status (Competent, Not yet
 * competent, Resubmit, Being marked, In progress, Not started) and the assessments behind it. Results the learner
 * can't see yet (held, hidden or not released) show as Being marked, never as a pass or fail.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class learner_progress {
    /** @var string[] Unit statuses, in the order a learner should act on them. */
    public const STATUSES = ['resubmit', 'noattempts', 'notstarted', 'inprogress', 'marking', 'notyetcompetent', 'competent'];

    /**
     * Whether the user is a learner in the course (their competencies are rated there).
     *
     * @param int $courseid
     * @param int $userid
     * @return bool
     */
    public static function is_learner(int $courseid, int $userid): bool {
        $context = \context_course::instance($courseid);
        return is_enrolled($context, $userid, '', true)
            && has_capability('moodle/competency:coursecompetencygradable', $context, $userid, false);
    }

    /**
     * The learner's progress in a course. Call as the learner (activities they can't see are left out).
     *
     * @param int $courseid
     * @param int $userid
     * @return stdClass courseid, name, url, total, achieved, counts (status => n), units (id, code, name, status,
     *     label, note, assessments (name, url, status, label))
     */
    public static function for_course(int $courseid, int $userid): stdClass {
        global $DB;
        $course = get_course($courseid);
        $units = marking::get_units($courseid);
        $assessments = marking::get_assessments($courseid, array_keys($units));
        $cells = [];
        foreach ($assessments as $cmid => $assessment) {
            $cells[$cmid] = marking::get_cells($assessment->cm, [$userid])[$userid] ?? null;
        }
        $ratings = $units ? $DB->get_records_select(
            'competency_usercompcourse',
            'courseid = :courseid AND userid = :userid AND competencyid ' . sms_export::in_list(array_keys($units)),
            ['courseid' => $courseid, 'userid' => $userid],
            '',
            'competencyid, grade, proficiency'
        ) : [];
        $credits = credit_transfer::for_user($userid);
        $isrpl = in_array($courseid, sms_export::get_rpl_course_ids(), true);

        $result = (object) [
            'courseid' => $courseid,
            'name' => format_string($course->fullname),
            'url' => (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false),
            'total' => count($units),
            'achieved' => 0,
            'counts' => array_fill_keys(self::STATUSES, 0),
            'units' => [],
        ];
        foreach ($units as $unitid => $unit) {
            $record = $DB->get_record('competency', ['id' => $unitid], 'id, idnumber, shortname');
            $items = [];
            $states = [];
            foreach ($assessments as $cmid => $assessment) {
                if (!in_array((int) $unitid, $assessment->unitids, true)) {
                    continue;
                }
                $state = self::assessment_state($assessment->cm, $cells[$cmid] ?? null, $userid);
                $states[] = $state;
                $items[] = (object) [
                    'name' => $assessment->cm->get_formatted_name(),
                    'url' => $assessment->cm->url ? $assessment->cm->url->out(false) : '',
                    'status' => $state,
                    'label' => get_string('mpa_' . $state, 'report_evidencereporter'),
                ];
            }
            $rating = $ratings[$unitid] ?? null;
            $note = '';
            if ($rating && $rating->grade !== null) {
                $status = (int) $rating->proficiency === 1 ? 'competent' : 'notyetcompetent';
                if ($status === 'competent' && isset($credits[$unitid])) {
                    $note = get_string('ctbadge', 'report_evidencereporter');
                } else if ($status === 'competent' && $isrpl) {
                    $note = terms::str('smsoutcome_rpl');
                }
            } else {
                $status = self::unit_status($states);
            }
            if ($status === 'competent') {
                $result->achieved++;
            }
            $result->counts[$status]++;
            $result->units[] = (object) [
                'id' => (int) $unitid,
                'code' => (string) $record->idnumber,
                'name' => self::unit_name((string) $record->idnumber, format_string($record->shortname)),
                'status' => $status,
                'label' => terms::str('mp_' . $status),
                'note' => $note,
                'assessments' => $items,
            ];
        }
        return $result;
    }

    /**
     * The learner's progress in each course they're a learner in that delivers units.
     *
     * @param int $userid
     * @return stdClass[] As {@see for_course()}
     */
    public static function for_user(int $userid): array {
        $result = [];
        foreach (enrol_get_users_courses($userid, true, 'id') as $course) {
            if (!marking::get_units((int) $course->id) || !self::is_learner((int) $course->id, $userid)) {
                continue;
            }
            $result[] = self::for_course((int) $course->id, $userid);
        }
        return $result;
    }

    /**
     * A unit's status from the states of its assessments, before the unit is rated.
     *
     * Resubmit comes first, then an assessment not passed with no attempts left. "Being marked" only shows once nothing
     * is left to do, so a unit with tasks still to do reads In progress, even when another task is waiting for marking.
     *
     * @param string[] $states Assessment states from {@see assessment_state()}
     * @return string resubmit, noattempts, notstarted, inprogress or marking
     */
    public static function unit_status(array $states): string {
        if (in_array('resubmit', $states, true)) {
            return 'resubmit';
        }
        if (in_array('noattempts', $states, true)) {
            return 'noattempts';
        }
        if (!$states || !array_diff($states, ['notstarted'])) {
            return 'notstarted';
        }
        if (array_intersect(['notstarted', 'started'], $states)) {
            return 'inprogress';
        }
        // Everything submitted: waiting for marking or for the unit to be signed off.
        return 'marking';
    }

    /**
     * A unit's name without its code in front, for competencies whose short name starts with the code.
     *
     * @param string $code Unit code (competency ID number)
     * @param string $name Competency short name
     * @return string
     */
    public static function unit_name(string $code, string $name): string {
        if ($code !== '' && stripos($name, $code) === 0) {
            $rest = trim(preg_replace('/^[\s:\-\x{2013}\x{2014}]+/u', '', substr($name, strlen($code))));
            return $rest !== '' ? $rest : $name;
        }
        return $name;
    }

    /**
     * An assessment's state as the learner may see it: done, resubmit, noattempts, marking, started or notstarted.
     *
     * @param \cm_info $cm
     * @param stdClass|null $cell From {@see marking::get_cells()}
     * @param int $userid
     * @return string
     */
    public static function assessment_state(\cm_info $cm, ?stdClass $cell, int $userid): string {
        if (!$cell) {
            return 'notstarted';
        }
        switch ($cell->status) {
            case marking::STATUS_TOMARK:
            case marking::STATUS_SUBMITTED:
            case marking::STATUS_NOTRELEASED:
            case marking::STATUS_FEEDBACK:
                return 'marking';
            case marking::STATUS_NOTSATISFACTORY:
                if (!self::grade_visible($cm, $userid)) {
                    return 'marking';
                }
                return empty($cell->noattemptsleft) ? 'resubmit' : 'noattempts';
            case marking::STATUS_SATISFACTORY:
            case marking::STATUS_MARKED:
                return self::grade_visible($cm, $userid) ? 'done' : 'marking';
            case marking::STATUS_INPROGRESS:
                return 'started';
        }
        return 'notstarted';
    }

    /**
     * Whether the learner can see their grade for the activity (not hidden in the gradebook, or held).
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return bool
     */
    private static function grade_visible(\cm_info $cm, int $userid): bool {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $grades = grade_get_grades($cm->course, 'mod', $cm->modname, $cm->instance, $userid);
        foreach ($grades->items ?? [] as $item) {
            if (!empty($item->hidden)) {
                return false;
            }
            $grade = $item->grades[$userid] ?? null;
            if ($grade && !empty($grade->hidden)) {
                return false;
            }
        }
        return true;
    }
}
