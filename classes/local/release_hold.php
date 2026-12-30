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
use grade_grade;
use grade_item;
use stdClass;

/**
 * Holds an assessment's grades from release until RA and LLN are recorded for every learner (see
 * {@see declarations}), for grade items that count toward the course's final grade.
 *
 * Held means hidden in the gradebook, which also hides assignment feedback. Until every learner is recorded, the whole
 * grade item is hidden; the hidden setting it had is kept and put back when the hold is lifted (if a teacher shows the
 * item while it's held, it's hidden again, and shown when the hold lifts). After that, a learner who joins later and
 * isn't recorded has only their own grade held, so other learners' released grades stay visible.
 *
 * In an activity with separate groups, each group is released once everyone in it is recorded (setting
 * releaseholdgroups, on by default). The grade item is shown when the first group is released, and learners in the
 * other groups have their own grade held until their group is done. A learner in several groups waits for all of them;
 * learners in no group are released together, like a group of their own.
 *
 * An assessment nobody can take yet (no learners enrolled) isn't decided either way: it's held when learners join.
 *
 * Assessments that already had grades when holds began are exempt as a whole (their grades stay as learners see them),
 * but learners without a grade in them are still held one by one.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class release_hold {
    /** @var string The table. */
    public const TABLE = 'report_evidencereporter_hold';

    /** @var string Held. */
    public const HELD = 'held';
    /** @var string Every learner was recorded once; later learners are held one by one. */
    public const CLEARED = 'cleared';
    /** @var string Had grades before holds began; learners without a grade are held one by one. */
    public const EXEMPT = 'exempt';
    /** @var string At least one group is released; learners in the other groups are held (their own rows). */
    public const GROUPS = 'groups';
    /** @var string A learner who joined a released group (or joined later) and is held on their own. */
    public const LATE = 'late';

    /** @var bool True while this class changes grade items (so its own changes aren't taken as a teacher's). */
    private static bool $updating = false;

    /**
     * Is holding turned on (site setting, on by default)?
     *
     * @return bool
     */
    public static function enabled(): bool {
        $value = get_config('report_evidencereporter', 'releasehold');
        return $value === false || $value === null || (bool) $value;
    }

    /**
     * Are an activity's grades released group by group? With separate groups, unless the site setting is off.
     *
     * @param cm_info $cm
     * @return bool
     */
    public static function by_group(cm_info $cm): bool {
        $value = get_config('report_evidencereporter', 'releaseholdgroups');
        return ($value === false || $value === null || (bool) $value)
            && (int) groups_get_activity_groupmode($cm) === SEPARATEGROUPS;
    }

    /**
     * The sets of learners released together: each group, and those in no group; or everyone, when grades aren't
     * released group by group. Read from the database, so it doesn't depend on which groups the current user may see.
     *
     * @param cm_info $cm
     * @param int[] $userids The activity's learners
     * @return int[][] Learners' ids in each set (none empty)
     */
    private static function get_sets(cm_info $cm, array $userids): array {
        global $DB;
        if (!$userids || !self::by_group($cm)) {
            return $userids ? [$userids] : [];
        }
        $join = '';
        $params = ['courseid' => $cm->course];
        if ($cm->groupingid) {
            $join = 'JOIN {groupings_groups} gg ON gg.groupid = g.id AND gg.groupingid = :groupingid';
            $params['groupingid'] = $cm->groupingid;
        }
        $members = $DB->get_records_sql("SELECT gm.id, gm.groupid, gm.userid
                                           FROM {groups_members} gm
                                           JOIN {groups} g ON g.id = gm.groupid
                                                {$join}
                                          WHERE g.courseid = :courseid AND g.participation = 1", $params);
        $learners = array_flip($userids);
        $sets = [];
        $grouped = [];
        foreach ($members as $member) {
            if (isset($learners[(int) $member->userid])) {
                $sets[(int) $member->groupid][] = (int) $member->userid;
                $grouped[(int) $member->userid] = true;
            }
        }
        if ($ungrouped = array_values(array_filter($userids, fn($userid) => !isset($grouped[$userid])))) {
            $sets[0] = $ungrouped;
        }
        return $sets;
    }

    /**
     * Is this class changing grade items right now?
     *
     * @return bool
     */
    public static function is_updating(): bool {
        return self::$updating;
    }

    /**
     * An activity's grade items.
     *
     * @param cm_info $cm
     * @return grade_item[]
     */
    public static function get_grade_items(cm_info $cm): array {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $items = grade_item::fetch_all(['itemtype' => 'mod', 'itemmodule' => $cm->modname,
            'iteminstance' => $cm->instance, 'courseid' => $cm->course]) ?: [];
        return array_values(array_filter($items, fn($item) => !$item->is_outcome_item()));
    }

    /**
     * Does a grade item count toward the course's final grade? Not when it has no grade (none or text), has no weight in
     * a Natural or Weighted mean category, or sits in a category that itself doesn't count.
     *
     * @param grade_item $item
     * @return bool
     */
    public static function counts_toward_final(grade_item $item): bool {
        if ((int) $item->gradetype === GRADE_TYPE_NONE || (int) $item->gradetype === GRADE_TYPE_TEXT) {
            return false;
        }
        $current = $item;
        $category = $item->get_parent_category();
        for ($depth = 0; $depth < 50 && $category; $depth++) {
            $aggregation = (int) $category->aggregation;
            if ($aggregation === GRADE_AGGREGATE_SUM) {
                $extracredit = (float) $current->aggregationcoef > 0;
                if (!empty($current->weightoverride) && (float) $current->aggregationcoef2 <= 0 && !$extracredit) {
                    return false;
                }
                if (empty($current->weightoverride) && (float) $current->grademax <= 0 && !$extracredit) {
                    return false;
                }
            } else if ($aggregation === GRADE_AGGREGATE_WEIGHTED_MEAN && (float) $current->aggregationcoef <= 0) {
                return false;
            }
            if (empty($category->parent)) {
                return true;
            }
            // A category's own grade item counts toward the category above it (its "parent category" is itself).
            $current = $category->load_grade_item();
            $category = $category->get_parent_category();
            if (!$current) {
                return true;
            }
        }
        return true;
    }

    /**
     * Where things stand for an activity, for the RA and LLN page and the marking page.
     *
     * @param cm_info $cm
     * @return stdClass applies (bool: holding is on and a grade item counts), held (bool: everyone's grades are held
     *                  now), learnersheld (int: learners whose own grade is held), exempt (bool), bygroup (bool: grades
     *                  are released group by group), heldusers (int[]: those learners), lateusers (int[]: the ones among
     *                  them held on their own, not with their group)
     */
    public static function status(cm_info $cm): stdClass {
        global $DB;
        $result = (object) ['applies' => false, 'held' => false, 'learnersheld' => 0, 'exempt' => false,
            'bygroup' => false, 'heldusers' => [], 'lateusers' => []];
        if (!self::enabled() || !declarations::available($cm)) {
            return $result;
        }
        $result->bygroup = self::by_group($cm);
        foreach (self::get_grade_items($cm) as $item) {
            if (self::counts_toward_final($item)) {
                $result->applies = true;
            }
        }
        $rows = $DB->get_records(self::TABLE, ['cmid' => $cm->id]);
        $states = [];
        foreach ($rows as $row) {
            if ((int) $row->userid === 0) {
                $states[(int) $row->gradeitemid] = $row->state;
                $result->held = $result->held || $row->state === self::HELD;
                $result->exempt = $result->exempt || $row->state === self::EXEMPT;
            }
        }
        foreach ($rows as $row) {
            $userid = (int) $row->userid;
            if ($userid === 0) {
                continue;
            }
            $result->heldusers[$userid] = $userid;
            if ($row->state === self::LATE || ($states[(int) $row->gradeitemid] ?? '') !== self::GROUPS) {
                $result->lateusers[$userid] = $userid;
            }
        }
        $result->heldusers = array_values($result->heldusers);
        $result->lateusers = array_values($result->lateusers);
        $result->learnersheld = count($result->heldusers);
        return $result;
    }

    /**
     * Are any of these learners' grades held now?
     *
     * @param stdClass $status See {@see status()}
     * @param int[] $userids
     * @return bool
     */
    public static function holds_any(stdClass $status, array $userids): bool {
        return $status->applies && ($status->held || array_intersect($status->heldusers, array_map('intval', $userids)));
    }

    /**
     * Hold or release an activity's grades, as its RA and LLN records now stand.
     *
     * @param cm_info $cm
     */
    public static function update(cm_info $cm): void {
        global $DB;
        $rows = [];
        foreach ($DB->get_records(self::TABLE, ['cmid' => $cm->id]) as $row) {
            $rows[(int) $row->gradeitemid][(int) $row->userid] = $row;
        }
        $items = self::get_grade_items($cm);
        $active = self::enabled() && declarations::available($cm)
            && array_filter($items, fn($item) => self::counts_toward_final($item));
        $learners = $active ? array_map('intval', array_keys(declarations::get_learners($cm))) : [];
        $outstanding = $learners ? array_values(array_intersect($learners, declarations::get_outstanding($cm))) : [];
        $sets = $outstanding ? self::get_sets($cm, $learners) : [];
        $seen = [];
        self::$updating = true;
        try {
            foreach ($items as $item) {
                $itemid = (int) $item->id;
                $seen[$itemid] = true;
                $itemrows = $rows[$itemid] ?? [];
                if (!$active || !self::counts_toward_final($item)) {
                    self::lift_all($item, $itemrows);
                    continue;
                }
                $itemrow = $itemrows[0] ?? null;
                if (!$learners && (!$itemrow || $itemrow->state === self::HELD)) {
                    // Nobody to record yet, so nothing is decided: it's held when learners join.
                    self::lift_all($item, $itemrows);
                    continue;
                }
                unset($itemrows[0]);
                if (!$itemrow || $itemrow->state === self::HELD) {
                    $held = self::learners_waiting($sets, $outstanding);
                    if ($held && count($held) === count($learners)) {
                        // The whole item is held: no one-by-one holds needed.
                        if (!$itemrow) {
                            self::add_row($cm, $item, 0, self::HELD, (int) $item->hidden);
                            self::set_item_hidden($item, 1);
                        } else {
                            self::keep_item_hidden($item, $itemrow);
                        }
                        self::lift_learners($item, $itemrows);
                        continue;
                    }
                    // Hide the learners still held before showing the item to the rest.
                    foreach ($held as $userid) {
                        if (!isset($itemrows[$userid])) {
                            $itemrows[$userid] = self::hold_learner($cm, $item, $userid, self::HELD);
                        }
                    }
                    $state = $held ? self::GROUPS : self::CLEARED;
                    if (!$itemrow) {
                        $itemrow = self::add_row($cm, $item, 0, $state, (int) $item->hidden);
                    } else {
                        self::set_item_hidden($item, (int) $itemrow->prevhidden);
                        self::set_state($itemrow, $state);
                    }
                }
                if ($itemrow->state === self::GROUPS) {
                    if ($outstanding) {
                        self::update_groups($cm, $item, $itemrows, $learners, $outstanding, $sets);
                        continue;
                    }
                    self::set_state($itemrow, self::CLEARED);
                }
                // Cleared or exempt: hold learners still to record, one by one (only those without a grade yet).
                foreach ($itemrows as $userid => $row) {
                    if (!in_array($userid, $outstanding)) {
                        self::lift_learners($item, [$userid => $row]);
                    } else {
                        self::keep_grade_hidden($item, $row);
                    }
                }
                foreach ($outstanding as $userid) {
                    if (isset($itemrows[$userid])) {
                        continue;
                    }
                    if (!self::has_grade($item, $userid)) {
                        self::hold_learner($cm, $item, $userid, self::HELD);
                    }
                }
            }
        } finally {
            self::$updating = false;
        }
        foreach (array_diff_key($rows, $seen) as $itemid => $gone) {
            $DB->delete_records(self::TABLE, ['gradeitemid' => $itemid]);
        }
    }

    /**
     * The learners in a set where someone is still to record.
     *
     * @param int[][] $sets See {@see get_sets()}
     * @param int[] $outstanding
     * @return int[]
     */
    private static function learners_waiting(array $sets, array $outstanding): array {
        $held = [];
        foreach ($sets as $userids) {
            if (array_intersect($userids, $outstanding)) {
                $held = array_merge($held, $userids);
            }
        }
        return array_values(array_unique($held));
    }

    /**
     * Some groups are released: release the ones now finished, and hold learners who've joined since. A learner who
     * joins a released group is held on their own, so grades the others can see stay visible.
     *
     * @param cm_info $cm
     * @param grade_item $item
     * @param stdClass[] $rows userid => row (learners held now)
     * @param int[] $learners
     * @param int[] $outstanding
     * @param int[][] $sets See {@see get_sets()}
     */
    private static function update_groups(
        cm_info $cm,
        grade_item $item,
        array $rows,
        array $learners,
        array $outstanding,
        array $sets
    ): void {
        $withgroup = array_keys(array_filter($rows, fn($row) => $row->state !== self::LATE));
        $late = array_diff(array_keys($rows), $withgroup);
        // Sets not released yet: someone in them is held with their group.
        $unreleased = array_filter($sets, fn($userids) => (bool) array_intersect($userids, $withgroup));
        $held = self::learners_waiting($unreleased, array_diff($outstanding, $late));
        foreach ($rows as $userid => $row) {
            if (in_array($userid, $row->state === self::LATE ? $outstanding : $held)) {
                self::keep_grade_hidden($item, $row);
            } else {
                self::lift_learners($item, [$userid => $row]);
            }
        }
        // Groups released before separate groups (or the setting) were turned off stay released.
        $join = self::by_group($cm) ? $held : [];
        foreach (array_diff($learners, array_keys($rows)) as $userid) {
            $state = in_array($userid, $join) ? self::HELD : (in_array($userid, $outstanding) ? self::LATE : null);
            if ($state !== null && !self::has_grade($item, $userid)) {
                self::hold_learner($cm, $item, $userid, $state);
            }
        }
    }

    /**
     * Update every activity in a course where RA and LLN are recorded.
     *
     * @param int $courseid
     */
    public static function update_course(int $courseid): void {
        $modinfo = get_fast_modinfo($courseid, -1);
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->deletioninprogress || !reasonable_adjustments::supports($cm->modname)) {
                continue;
            }
            self::update($cm);
        }
    }

    /**
     * Lift every hold on an activity (when it's deleted) and forget it.
     *
     * @param int $cmid
     */
    public static function delete_for_activity(int $cmid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['cmid' => $cmid]);
    }

    /**
     * When holds begin (install or upgrade): mark assessments that already have grades exempt, so grades learners can
     * see now stay visible.
     *
     * @return int How many grade items were exempted
     */
    public static function exempt_graded(): int {
        global $DB;
        $modnames = tool_details::get_modnames();
        [$insql, $params] = $DB->get_in_or_equal($modnames, SQL_PARAMS_NAMED, 'rhm');
        $items = $DB->get_recordset_sql("SELECT gi.id, gi.hidden, cm.id AS cmid
                                           FROM {grade_items} gi
                                           JOIN {modules} m ON m.name = gi.itemmodule
                                           JOIN {course_modules} cm ON cm.module = m.id AND cm.instance = gi.iteminstance
                                                AND cm.course = gi.courseid
                                          WHERE gi.itemtype = 'mod' AND gi.itemmodule {$insql}
                                            AND EXISTS (SELECT 1 FROM {grade_grades} gg
                                                         WHERE gg.itemid = gi.id AND gg.finalgrade IS NOT NULL)
                                            AND NOT EXISTS (SELECT 1 FROM {" . self::TABLE . "} h
                                                             WHERE h.gradeitemid = gi.id AND h.userid = 0)", $params);
        $count = 0;
        $now = time();
        foreach ($items as $item) {
            $DB->insert_record(self::TABLE, ['cmid' => (int) $item->cmid, 'gradeitemid' => (int) $item->id, 'userid' => 0,
                'state' => self::EXEMPT, 'prevhidden' => (int) $item->hidden, 'timecreated' => $now, 'timemodified' => $now]);
            $count++;
        }
        $items->close();
        return $count;
    }

    /**
     * On upgrade: forget releases decided before an assessment had any grades. Before 0.86.0, one built before learners
     * were enrolled counted as released, so its grades were only ever held one by one. The next check decides again.
     *
     * @return int How many
     */
    public static function reset_ungraded(): int {
        global $DB;
        $sql = "SELECT h.id
                  FROM {" . self::TABLE . "} h
                 WHERE h.userid = 0 AND h.state = :cleared
                       AND NOT EXISTS (SELECT 1 FROM {grade_grades} gg
                                        WHERE gg.itemid = h.gradeitemid AND gg.finalgrade IS NOT NULL)";
        $ids = $DB->get_fieldset_sql($sql, ['cleared' => self::CLEARED]);
        foreach (array_chunk($ids, 500) as $chunk) {
            $DB->delete_records_list(self::TABLE, 'id', $chunk);
        }
        return count($ids);
    }

    /**
     * Add a hold record.
     *
     * @param cm_info $cm
     * @param grade_item $item
     * @param int $userid
     * @param string $state
     * @param int $prevhidden
     * @return stdClass
     */
    private static function add_row(cm_info $cm, grade_item $item, int $userid, string $state, int $prevhidden): stdClass {
        global $DB;
        $row = (object) ['cmid' => (int) $cm->id, 'gradeitemid' => (int) $item->id, 'userid' => $userid,
            'state' => $state, 'prevhidden' => $prevhidden, 'timecreated' => time(), 'timemodified' => time()];
        $row->id = $DB->insert_record(self::TABLE, $row);
        return $row;
    }

    /**
     * Change what a grade item's record says.
     *
     * @param stdClass $row
     * @param string $state
     */
    private static function set_state(stdClass $row, string $state): void {
        global $DB;
        $row->state = $state;
        $row->timemodified = time();
        $DB->update_record(self::TABLE, $row);
    }

    /**
     * Does the learner have a grade for this item already?
     *
     * @param grade_item $item
     * @param int $userid
     * @return bool
     */
    private static function has_grade(grade_item $item, int $userid): bool {
        $grade = grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);
        return $grade && $grade->finalgrade !== null;
    }

    /**
     * Hold one learner's grade.
     *
     * @param cm_info $cm
     * @param grade_item $item
     * @param int $userid
     * @param string $state HELD or LATE
     * @return stdClass The record
     */
    private static function hold_learner(cm_info $cm, grade_item $item, int $userid, string $state): stdClass {
        $grade = grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);
        $row = self::add_row($cm, $item, $userid, $state, $grade ? (int) $grade->hidden : 0);
        self::set_grade_hidden($item, $userid, 1);
        return $row;
    }

    /**
     * Lift every hold on a grade item and forget it (it no longer counts, or holding is off).
     *
     * @param grade_item $item
     * @param stdClass[] $rows userid => row
     */
    private static function lift_all(grade_item $item, array $rows): void {
        global $DB;
        if (isset($rows[0]) && $rows[0]->state === self::HELD) {
            self::set_item_hidden($item, (int) $rows[0]->prevhidden);
            $DB->delete_records(self::TABLE, ['id' => $rows[0]->id]);
        }
        unset($rows[0]);
        self::lift_learners($item, $rows);
    }

    /**
     * Lift one-by-one holds.
     *
     * @param grade_item $item
     * @param stdClass[] $rows userid => row
     */
    private static function lift_learners(grade_item $item, array $rows): void {
        global $DB;
        foreach ($rows as $userid => $row) {
            self::set_grade_hidden($item, (int) $userid, (int) $row->prevhidden);
            $DB->delete_records(self::TABLE, ['id' => $row->id]);
        }
    }

    /**
     * The item is held: if someone showed it (or set a hidden-until date), keep that to put back later, and hide it.
     *
     * @param grade_item $item
     * @param stdClass $row
     */
    private static function keep_item_hidden(grade_item $item, stdClass $row): void {
        global $DB;
        if ((int) $item->hidden === 1) {
            return;
        }
        $row->prevhidden = (int) $item->hidden;
        $row->timemodified = time();
        $DB->update_record(self::TABLE, $row);
        self::set_item_hidden($item, 1);
    }

    /**
     * A learner's grade is held: likewise.
     *
     * @param grade_item $item
     * @param stdClass $row
     */
    private static function keep_grade_hidden(grade_item $item, stdClass $row): void {
        global $DB;
        $grade = grade_grade::fetch(['itemid' => $item->id, 'userid' => $row->userid]);
        if ($grade && (int) $grade->hidden === 1) {
            return;
        }
        $row->prevhidden = $grade ? (int) $grade->hidden : 0;
        $row->timemodified = time();
        $DB->update_record(self::TABLE, $row);
        self::set_grade_hidden($item, (int) $row->userid, 1);
    }

    /**
     * Set a grade item's hidden value (directly: Moodle's set_hidden() would also show its category).
     *
     * @param grade_item $item
     * @param int $hidden
     */
    private static function set_item_hidden(grade_item $item, int $hidden): void {
        if ((int) $item->hidden === $hidden) {
            return;
        }
        $item->hidden = $hidden;
        $item->update('report_evidencereporter');
    }

    /**
     * Set one learner's grade hidden value, creating an empty grade to hold if they have none yet.
     *
     * @param grade_item $item
     * @param int $userid
     * @param int $hidden
     */
    private static function set_grade_hidden(grade_item $item, int $userid, int $hidden): void {
        $grade = grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);
        if (!$grade) {
            if (!$hidden) {
                return;
            }
            $grade = new grade_grade(['itemid' => $item->id, 'userid' => $userid], false);
            $grade->grade_item = $item;
            $grade->hidden = $hidden;
            $grade->insert('report_evidencereporter');
            return;
        }
        if ((int) $grade->hidden === $hidden) {
            return;
        }
        $grade->grade_item = $item;
        $grade->hidden = $hidden;
        $grade->update('report_evidencereporter');
    }
}
