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

use core_competency\api;
use core_competency\competency;
use core_competency\course_competency;
use stdClass;

/**
 * Sign off units: rate several learners' units Competent in a course in one go, through Moodle's own rating (the same
 * as the Rate button), so the evidence trail, learning plans, the status change log and SMS reporting all follow as
 * usual. Only units ready to sign off (every assessment satisfactory, RA and LLN recorded) unless the user may sign off
 * any unit. Not yet competent stays a one-at-a-time decision in Moodle's rating window.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signoff {
    /** @var string Capability to sign off units that aren't ready. */
    public const CAPABILITY_ANY = 'report/evidencereporter:signoffany';

    /**
     * Whether the user can sign off units in the course: marks there, and can rate competencies.
     *
     * @param \context_course $context
     * @return bool
     */
    public static function can_sign_off(\context_course $context): bool {
        return has_capability('report/evidencereporter:marking', $context)
            && has_capability('moodle/competency:competencygrade', $context);
    }

    /**
     * Units the course delivers (something at or under them is in the course) that aren't in the course themselves,
     * so can't be rated there.
     *
     * @param int $courseid
     * @return stdClass[] unitid => unit (id, label, frameworkid)
     */
    public static function get_unlinked_units(int $courseid): array {
        global $DB;
        $linked = array_map('intval', $DB->get_fieldset_select(
            'competency_coursecomp',
            'competencyid',
            'courseid = :courseid',
            ['courseid' => $courseid]
        ));
        return array_filter(marking::get_units($courseid), fn($unit) => !in_array((int) $unit->id, $linked, true));
    }

    /**
     * Add units to the course so they can be rated there: rule Do nothing, not linked to any activity.
     *
     * @param int $courseid
     * @param int[] $unitids
     * @return int Units added
     */
    public static function link_units(int $courseid, array $unitids): int {
        $unlinked = self::get_unlinked_units($courseid);
        $added = 0;
        foreach ($unitids as $unitid) {
            if (!isset($unlinked[(int) $unitid])) {
                continue;
            }
            api::add_competency_to_course($courseid, (int) $unitid);
            $record = course_competency::get_record(['courseid' => $courseid, 'competencyid' => (int) $unitid]);
            if ($record && (int) $record->get('ruleoutcome') !== course_competency::OUTCOME_NONE) {
                api::set_course_competency_ruleoutcome($record, course_competency::OUTCOME_NONE);
            }
            $added++;
        }
        status_log::reset_cache();
        return $added;
    }

    /**
     * The grade that means Competent for a unit: the scale's default if it's proficient, else its lowest proficient
     * grade.
     *
     * @param int $unitid
     * @return int|null Null if the scale has no proficient grade
     */
    public static function competent_grade(int $unitid): ?int {
        $competency = new competency($unitid);
        $config = json_decode((string) $competency->get_scale_configuration(), true) ?: [];
        array_shift($config);
        $proficient = array_values(array_filter($config, fn($item) => !empty($item['proficient'])));
        if (!$proficient) {
            return null;
        }
        foreach ($proficient as $item) {
            if (!empty($item['scaledefault'])) {
                return (int) $item['id'];
            }
        }
        return (int) min(array_column($proficient, 'id'));
    }

    /**
     * The grid for signing off: the course's units (rateable or not), and each learner's state for each unit.
     *
     * @param int $courseid
     * @param int $groupid
     * @return stdClass units (unitid => unit), unlinked (unitid => unit), rows (userid, user, units: unitid => state)
     */
    public static function grid(int $courseid, int $groupid = 0): stdClass {
        $build = marking::build($courseid, null, $groupid);
        $rows = $build->rows;
        usort($rows, fn($a, $b) => [$a->user->lastname, $a->user->firstname] <=> [$b->user->lastname, $b->user->firstname]);
        return (object) [
            'units' => $build->units,
            'unlinked' => self::get_unlinked_units($courseid),
            'rows' => $rows,
        ];
    }

    /**
     * Sign off learners' units: rate each Competent in the course with the note. Rechecks each one first.
     *
     * @param int $courseid
     * @param array $selected [[userid, unitid], ...]
     * @param string $note
     * @param int $groupid The group shown, so learners outside it aren't rated
     * @return stdClass done (count), skipped ([[userid, unitid, reason]])
     */
    public static function sign_off(int $courseid, array $selected, string $note, int $groupid = 0): stdClass {
        $context = \context_course::instance($courseid);
        require_capability('moodle/competency:competencygrade', $context);
        $any = has_capability(self::CAPABILITY_ANY, $context);
        $grid = self::grid($courseid, $groupid);
        $states = [];
        foreach ($grid->rows as $row) {
            $states[(int) $row->userid] = $row->units;
        }
        $result = (object) ['done' => 0, 'skipped' => []];
        foreach ($selected as [$userid, $unitid]) {
            $userid = (int) $userid;
            $unitid = (int) $unitid;
            $state = $states[$userid][$unitid] ?? null;
            $reason = null;
            if (!$state || isset($grid->unlinked[$unitid])) {
                $reason = 'notavailable';
            } else if ($state->rated) {
                $reason = 'alreadyrated';
            } else if (!$state->ready && !$any) {
                $reason = 'notready';
            } else if (($grade = self::competent_grade($unitid)) === null) {
                $reason = 'noproficient';
            }
            if ($reason) {
                $result->skipped[] = [$userid, $unitid, $reason];
                continue;
            }
            api::grade_competency_in_course($courseid, $userid, $unitid, $grade, $note !== '' ? $note : null);
            $result->done++;
        }
        return $result;
    }
}
