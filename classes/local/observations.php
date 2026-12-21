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
use context_course;
use context_module;
use moodle_url;
use stdClass;

/**
 * Observation sessions on checklists (mod_checklist): mark a group, or one learner, on one occasion by tapping, without
 * changing the Checklist plugin. Each tap is saved straight away: the session keeps its own record (date, setting,
 * observer, each mark and comment, and an overall comment per learner), and the checklist's own teacher mark is updated
 * so its report, grade and completion stay right. An item is Yes on the checklist once it's been seen on any occasion:
 * a later No doesn't wipe an earlier Yes, but it stays in the session's record.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observations {
    /** @var string Sessions. */
    public const TABLE = 'report_evidencereporter_obs';
    /** @var string Learners in a session. */
    public const LEARNERS = 'report_evidencereporter_obsl';
    /** @var string Marks in a session. */
    public const MARKS = 'report_evidencereporter_obsm';

    /** @var string User preference: the group layout (learners, items or item). */
    public const PREFERENCE = 'report_evidencereporter_obslayout';

    /** @var int Session still open: marks can change. */
    public const STATUS_OPEN = 0;
    /** @var int Session finished, with the assessor's declaration. */
    public const STATUS_FINISHED = 1;

    /** @var int Checklist auto-update setting: items linked to activities update themselves. */
    private const AUTOUPDATE_YES = 2;
    /** @var int Checklist marking: teacher only. */
    private const MARKING_TEACHER = 1;

    /**
     * The checklist behind an activity.
     *
     * @param int $cmid
     * @return stdClass|null
     */
    public static function get_checklist(int $cmid): ?stdClass {
        global $DB;
        if (!checklist_items::is_installed()) {
            return null;
        }
        return $DB->get_record_sql(
            "SELECT ch.*
               FROM {checklist} ch
               JOIN {course_modules} cm ON cm.instance = ch.id
               JOIN {modules} m ON m.id = cm.module AND m.name = 'checklist'
              WHERE cm.id = :cmid",
            ['cmid' => $cmid]
        ) ?: null;
    }

    /**
     * Can assessors mark this activity by observation here? A checklist with teacher marks (not learners only).
     *
     * @param cm_info $cm
     * @return bool
     */
    public static function available(cm_info $cm): bool {
        if ($cm->modname !== 'checklist' || !checklist_items::is_installed()) {
            return false;
        }
        $checklist = self::get_checklist((int) $cm->id);
        return $checklist && (int) $checklist->teacheredit !== checklist_items::MARKING_STUDENT;
    }

    /**
     * Can the current user observe and mark learners on this checklist?
     *
     * @param cm_info $cm
     * @return bool
     */
    public static function can_observe(cm_info $cm): bool {
        return self::available($cm)
            && has_capability('mod/checklist:updateother', context_module::instance($cm->id))
            && has_capability('report/evidencereporter:marking', context_course::instance($cm->course));
    }

    /**
     * Throw unless the current user can observe on this checklist.
     *
     * @param cm_info $cm
     */
    public static function require_observe(cm_info $cm): void {
        if (!self::available($cm)) {
            throw new \moodle_exception('obsnotavailable', 'report_evidencereporter');
        }
        require_capability('mod/checklist:updateother', context_module::instance($cm->id));
        require_capability('report/evidencereporter:marking', context_course::instance($cm->course));
    }

    /**
     * Do one thing in a session (a tap on the page or in the app) and say what changed.
     *
     * @param stdClass $session
     * @param string $action cell (cycle the mark), set (a given mark), item (everyone present), learner (all their
     *     items), absent, comment (on an item), overall, finish (with the declaration), reopen
     * @param int $userid
     * @param int $itemid
     * @param int $mark For set; for absent and finish, 1 or 0
     * @param string $text For comment and overall
     * @return array cells (changed cells, see {@see cell()}), learners (userid, absent, comment)
     */
    public static function apply_action(
        stdClass $session,
        string $action,
        int $userid = 0,
        int $itemid = 0,
        int $mark = 0,
        string $text = ''
    ): array {
        $out = fn(stdClass $cell): array => ['userid' => $cell->userid, 'itemid' => $cell->itemid, 'mark' => $cell->mark,
            'comment' => $cell->comment, 'checklist' => $cell->checklist];
        $learners = fn(): array => array_values(array_map(
            fn($l) => ['userid' => $l->userid, 'absent' => $l->absent, 'comment' => $l->comment],
            self::learners((int) $session->id)
        ));
        $result = ['cells' => [], 'learners' => []];
        switch ($action) {
            case 'cell':
                // Tap to cycle: not marked, Yes, No, not marked.
                $next = [checklist_items::MARK_UNDECIDED => checklist_items::MARK_YES,
                    checklist_items::MARK_YES => checklist_items::MARK_NO,
                    checklist_items::MARK_NO => checklist_items::MARK_UNDECIDED];
                $current = self::cell($session, $userid, $itemid)->mark;
                $result['cells'][] = $out(self::set_mark($session, $userid, $itemid, $next[$current] ?? 0));
                break;
            case 'set':
                $result['cells'][] = $out(self::set_mark($session, $userid, $itemid, $mark));
                break;
            case 'item':
                self::toggle_item($session, $itemid);
                $result['cells'] = array_map($out, self::cells($session));
                break;
            case 'learner':
                self::toggle_learner($session, $userid);
                $result['cells'] = array_map($out, self::cells($session));
                break;
            case 'absent':
                self::set_absent($session, $userid, (bool) $mark);
                $result['learners'] = $learners();
                break;
            case 'comment':
                self::set_comment($session, $userid, $itemid, $text);
                $result['cells'][] = $out(self::cell($session, $userid, $itemid));
                break;
            case 'overall':
                self::set_overall($session, $userid, $text);
                $result['learners'] = $learners();
                break;
            case 'finish':
                if (!$mark) {
                    throw new \moodle_exception('obsdeclarerequired', 'report_evidencereporter');
                }
                self::finish($session);
                break;
            case 'reopen':
                self::reopen($session);
                break;
            default:
                throw new \moodle_exception('invalidparameter', 'debug');
        }
        return $result;
    }

    /**
     * Throw unless the current user can work in this session: they can observe on the checklist, and (in separate
     * groups) the session's group or learner is one they can see.
     *
     * @param stdClass $session
     * @param cm_info $cm
     */
    public static function require_session(stdClass $session, cm_info $cm): void {
        global $USER;
        self::require_observe($cm);
        $context = context_module::instance($cm->id);
        if (
            groups_get_activity_groupmode($cm) != SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', $context)
                || (int) $session->createdby === (int) $USER->id
        ) {
            return;
        }
        $visible = $session->userid ? isset(marking::get_learners((int) $cm->course)[(int) $session->userid])
            : ($session->groupid && groups_is_member((int) $session->groupid));
        if (!$visible) {
            throw new \moodle_exception('nopermissions', 'error', '', get_string('obstitle', 'report_evidencereporter'));
        }
    }

    /**
     * The checklist's items, in order, with what can be marked here.
     *
     * @param int $cmid
     * @return stdClass[] itemid => id, number, text, isheading, optional, disabled (updated by the checklist itself from
     *     another activity), competencies (labels of the criteria it's mapped to)
     */
    public static function items(int $cmid): array {
        $items = checklist_mappings::items($cmid);
        $checklist = self::get_checklist($cmid);
        $disabled = $checklist ? self::disabled_items($checklist) : [];
        $mapped = checklist_mappings::get_for_cm($cmid);
        $labels = checklist_mappings::labels(array_unique(array_merge([], ...array_values($mapped))));
        foreach ($items as $id => $item) {
            $item->disabled = in_array($id, $disabled);
            $item->competencies = array_values(array_intersect_key($labels, array_flip($mapped[$id] ?? [])));
        }
        return $items;
    }

    /**
     * Items the checklist ticks itself (linked to another activity or course): teachers can't mark them (as in the
     * checklist's own report).
     *
     * @param stdClass $checklist
     * @return int[]
     */
    private static function disabled_items(stdClass $checklist): array {
        global $DB;
        if (
            (int) $checklist->autoupdate !== self::AUTOUPDATE_YES
                || (int) $checklist->teacheredit !== self::MARKING_TEACHER
        ) {
            return [];
        }
        $result = [];
        $select = "checklist = ? AND userid = 0
                   AND ((moduleid IS NOT NULL AND moduleid > 0) OR (linkcourseid IS NOT NULL AND linkcourseid > 0))";
        foreach ($DB->get_records_select('checklist_item', $select, [$checklist->id], '', 'id, moduleid, linkcourseid') as $item) {
            if ($item->moduleid) {
                $result[] = (int) $item->id;
            } else if ($DB->record_exists('course', ['id' => $item->linkcourseid])) {
                $completion = new \completion_info(get_course($item->linkcourseid));
                if ($completion->is_enabled()) {
                    $result[] = (int) $item->id;
                }
            }
        }
        return $result;
    }

    /**
     * The groups the current user can start a session for: their groups, and "All learners" when they may see
     * everyone (no separate groups, or they can access all groups).
     *
     * @param cm_info $cm
     * @return string[] groupid => name (0: All learners)
     */
    public static function group_options(cm_info $cm): array {
        $groups = [];
        $context = context_module::instance($cm->id);
        if (
            groups_get_activity_groupmode($cm) != SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', $context)
        ) {
            $groups[0] = get_string('obsalllearners', 'report_evidencereporter');
        }
        foreach (groups_get_activity_allowed_groups($cm) as $group) {
            $groups[(int) $group->id] = format_string($group->name);
        }
        return $groups ?: [0 => get_string('obsalllearners', 'report_evidencereporter')];
    }

    /**
     * Start a session: a group (or everyone the user can see), or one learner.
     *
     * @param cm_info $cm
     * @param int $groupid The group observed (0: everyone the user may see; ignored for one learner)
     * @param int $userid One learner (0: a group session)
     * @param int $date The occasion's date
     * @param string $setting Where it took place
     * @param int $observerid Who observed
     * @return int The session's id
     */
    public static function create_session(
        cm_info $cm,
        int $groupid,
        int $userid,
        int $date,
        string $setting,
        int $observerid
    ): int {
        global $DB, $USER;
        $learners = marking::get_learners((int) $cm->course, $userid ? 0 : $groupid);
        if ($userid) {
            if (!isset($learners[$userid])) {
                throw new \moodle_exception('obsnotlearner', 'report_evidencereporter');
            }
            $learners = [$userid => $learners[$userid]];
        }
        $now = time();
        $id = (int) $DB->insert_record(self::TABLE, (object) [
            'cmid' => (int) $cm->id,
            'courseid' => (int) $cm->course,
            'groupid' => $userid ? 0 : $groupid,
            'userid' => $userid,
            'observedate' => $date ?: $now,
            'setting' => \core_text::substr(trim($setting), 0, 255),
            'observerid' => $observerid ?: (int) $USER->id,
            'createdby' => (int) $USER->id,
            'status' => self::STATUS_OPEN,
            'declared' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
            'timefinished' => 0,
        ]);
        foreach (array_keys($learners) as $learnerid) {
            $DB->insert_record(self::LEARNERS, (object) ['sessionid' => $id, 'userid' => (int) $learnerid, 'absent' => 0,
                'comment' => null, 'commentby' => 0, 'timemodified' => $now]);
        }
        return $id;
    }

    /**
     * A session.
     *
     * @param int $id
     * @return stdClass
     */
    public static function get_session(int $id): stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * The learners in a session, by surname.
     *
     * @param int $sessionid
     * @return stdClass[] userid => userid, absent, comment, user (name fields)
     */
    public static function learners(int $sessionid): array {
        global $DB;
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $result = [];
        foreach (
            $DB->get_records_sql(
                "SELECT l.userid, l.absent, l.comment, l.commentby, u.id, {$namefields}
                   FROM {" . self::LEARNERS . "} l
                   JOIN {user} u ON u.id = l.userid
                  WHERE l.sessionid = :sessionid AND u.deleted = 0
               ORDER BY u.lastname, u.firstname, u.id",
                ['sessionid' => $sessionid]
            ) as $row
        ) {
            $result[(int) $row->userid] = (object) ['userid' => (int) $row->userid, 'absent' => (bool) $row->absent,
                'comment' => (string) $row->comment, 'user' => $row];
        }
        return $result;
    }

    /**
     * The session's marks.
     *
     * @param int $sessionid
     * @return array userid => itemid => stdClass (mark, comment, prevmark)
     */
    public static function marks(int $sessionid): array {
        global $DB;
        $result = [];
        foreach ($DB->get_records(self::MARKS, ['sessionid' => $sessionid]) as $row) {
            $result[(int) $row->userid][(int) $row->itemid] = $row;
        }
        return $result;
    }

    /**
     * The checklist's current teacher marks.
     *
     * @param int $cmid
     * @param int[] $userids
     * @return array userid => itemid => mark
     */
    public static function checklist_marks(int $cmid, array $userids): array {
        global $DB;
        $items = array_keys(checklist_mappings::items($cmid));
        if (!$items || !$userids) {
            return [];
        }
        [$isql, $iparams] = $DB->get_in_or_equal($items, SQL_PARAMS_NAMED, 'oi');
        [$usql, $uparams] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED, 'ou');
        $result = [];
        foreach (
            $DB->get_recordset_select(
                'checklist_check',
                "item {$isql} AND userid {$usql}",
                $iparams + $uparams,
                '',
                'id, item, userid, teachermark'
            ) as $row
        ) {
            $result[(int) $row->userid][(int) $row->item] = (int) $row->teachermark;
        }
        return $result;
    }

    /**
     * Throw unless the session can be changed: open, and the learner is in it.
     *
     * @param stdClass $session
     * @param int|null $userid
     */
    private static function require_open(stdClass $session, ?int $userid = null): void {
        global $DB;
        if ((int) $session->status !== self::STATUS_OPEN) {
            throw new \moodle_exception('obsfinishedalready', 'report_evidencereporter');
        }
        if ($userid !== null && !$DB->record_exists(self::LEARNERS, ['sessionid' => $session->id, 'userid' => $userid])) {
            throw new \moodle_exception('obsnotlearner', 'report_evidencereporter');
        }
    }

    /**
     * Set one learner's mark on one item, and update the checklist.
     *
     * @param stdClass $session
     * @param int $userid
     * @param int $itemid
     * @param int $mark One of checklist_items::MARK_
     * @return stdClass The cell, see {@see cell()}
     */
    public static function set_mark(stdClass $session, int $userid, int $itemid, int $mark): stdClass {
        global $DB;
        self::require_open($session, $userid);
        if ($DB->get_field(self::LEARNERS, 'absent', ['sessionid' => $session->id, 'userid' => $userid])) {
            throw new \moodle_exception('obsisabsent', 'report_evidencereporter');
        }
        self::set_marks($session, [$userid => [$itemid => $mark]]);
        return self::cell($session, $userid, $itemid);
    }

    /**
     * Set many marks at once, then update the checklist for each learner once.
     *
     * @param stdClass $session
     * @param array $marks userid => itemid => mark
     */
    private static function set_marks(stdClass $session, array $marks): void {
        global $DB, $USER;
        if (!$marks) {
            return;
        }
        $items = self::items((int) $session->cmid);
        $absent = $DB->get_records_menu(self::LEARNERS, ['sessionid' => $session->id], '', 'userid, absent');
        $current = self::checklist_marks((int) $session->cmid, array_keys($marks));
        $now = time();
        $changed = [];
        foreach ($marks as $userid => $usermarks) {
            if (!empty($absent[$userid])) {
                continue;
            }
            foreach ($usermarks as $itemid => $mark) {
                $item = $items[$itemid] ?? null;
                if (
                    !$item || $item->isheading || $item->disabled
                        || !in_array($mark, [checklist_items::MARK_UNDECIDED, checklist_items::MARK_YES, checklist_items::MARK_NO])
                ) {
                    continue;
                }
                $row = $DB->get_record(self::MARKS, ['sessionid' => $session->id, 'userid' => $userid, 'itemid' => $itemid]);
                if ($row) {
                    if ((int) $row->mark === $mark) {
                        continue;
                    }
                    $DB->update_record(self::MARKS, (object) ['id' => $row->id, 'mark' => $mark,
                        'markedby' => (int) $USER->id, 'timemodified' => $now]);
                } else {
                    if ($mark === checklist_items::MARK_UNDECIDED) {
                        continue;
                    }
                    $DB->insert_record(self::MARKS, (object) ['sessionid' => $session->id, 'userid' => $userid,
                        'itemid' => $itemid, 'mark' => $mark, 'prevmark' => $current[$userid][$itemid] ?? 0,
                        'comment' => null, 'markedby' => (int) $USER->id, 'timemodified' => $now]);
                }
                $changed[$userid][] = $itemid;
            }
        }
        if ($changed) {
            $DB->set_field(self::TABLE, 'timemodified', $now, ['id' => $session->id]);
            self::sync($session, $changed);
        }
    }

    /**
     * Update the checklist's teacher marks from the observations: Yes if seen on any occasion (or already Yes before
     * this session changed it); else No if marked No on any; else not marked. Locked Yes marks are left alone.
     *
     * @param stdClass $session
     * @param array $changed userid => itemid[]
     */
    private static function sync(stdClass $session, array $changed): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/mod/checklist/lib.php');
        $checklist = self::get_checklist((int) $session->cmid);
        if (!$checklist) {
            return;
        }
        $context = context_module::instance($session->cmid);
        $locked = !empty($checklist->lockteachermarks) && !has_capability('mod/checklist:updatelocked', $context);
        foreach ($changed as $userid => $itemids) {
            [$isql, $params] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED);
            $params['userid'] = $userid;
            $params['cmid'] = $session->cmid;
            $rows = $DB->get_records_sql(
                "SELECT m.id, m.itemid, m.mark, m.prevmark, m.sessionid
                   FROM {" . self::MARKS . "} m
                   JOIN {" . self::TABLE . "} s ON s.id = m.sessionid
                  WHERE s.cmid = :cmid AND m.userid = :userid AND m.itemid {$isql}",
                $params
            );
            $seen = [];
            foreach ($rows as $row) {
                foreach ([(int) $row->mark, (int) $row->prevmark] as $value) {
                    $seen[(int) $row->itemid][$value] = true;
                }
            }
            $checks = \mod_checklist\local\checklist_check::fetch_by_userid_itemids($userid, $itemids);
            $update = false;
            foreach ($itemids as $itemid) {
                $target = !empty($seen[$itemid][checklist_items::MARK_YES]) ? checklist_items::MARK_YES
                    : (!empty($seen[$itemid][checklist_items::MARK_NO]) ? checklist_items::MARK_NO
                    : checklist_items::MARK_UNDECIDED);
                $check = $checks[$itemid] ?? null;
                $now = $check ? (int) $check->teachermark : checklist_items::MARK_UNDECIDED;
                if ($now === $target || ($locked && $now === checklist_items::MARK_YES)) {
                    continue;
                }
                if (!$check) {
                    $check = new \mod_checklist\local\checklist_check(['item' => $itemid, 'userid' => $userid], false);
                }
                $check->set_teachermark($target, (int) $USER->id);
                $check->save();
                $update = true;
            }
            if ($update) {
                \mod_checklist\event\teacher_checks_updated::create(['contextid' => $context->id,
                    'objectid' => $checklist->id, 'relateduserid' => $userid])->trigger();
                checklist_update_grades($checklist, $userid);
            }
        }
    }

    /**
     * Mark an item Yes for everyone present; if they all have it already, clear it for them all.
     *
     * @param stdClass $session
     * @param int $itemid
     */
    public static function toggle_item(stdClass $session, int $itemid): void {
        self::require_open($session);
        $present = array_filter(self::learners((int) $session->id), fn($l) => !$l->absent);
        $marks = self::marks((int) $session->id);
        $allyes = $present && !array_filter(
            array_keys($present),
            fn($userid) => (int) ($marks[$userid][$itemid]->mark ?? 0) !== checklist_items::MARK_YES
        );
        $mark = $allyes ? checklist_items::MARK_UNDECIDED : checklist_items::MARK_YES;
        $set = [];
        foreach (array_keys($present) as $userid) {
            $set[$userid] = [$itemid => $mark];
        }
        self::set_marks($session, $set);
    }

    /**
     * Mark every item Yes for one learner; if they have them all already, clear them.
     *
     * @param stdClass $session
     * @param int $userid
     */
    public static function toggle_learner(stdClass $session, int $userid): void {
        self::require_open($session, $userid);
        $items = array_filter(self::items((int) $session->cmid), fn($i) => !$i->isheading && !$i->disabled);
        $marks = self::marks((int) $session->id)[$userid] ?? [];
        $allyes = $items && !array_filter(
            array_keys($items),
            fn($itemid) => (int) ($marks[$itemid]->mark ?? 0) !== checklist_items::MARK_YES
        );
        $mark = $allyes ? checklist_items::MARK_UNDECIDED : checklist_items::MARK_YES;
        self::set_marks($session, [$userid => array_fill_keys(array_keys($items), $mark)]);
    }

    /**
     * Mark a learner absent (bulk marks skip them) or present.
     *
     * @param stdClass $session
     * @param int $userid
     * @param bool $absent
     */
    public static function set_absent(stdClass $session, int $userid, bool $absent): void {
        global $DB;
        self::require_open($session, $userid);
        $marked = $DB->record_exists_select(self::MARKS, 'sessionid = ? AND userid = ? AND mark > 0', [$session->id, $userid]);
        if ($absent && $marked) {
            throw new \moodle_exception('obsabsentmarked', 'report_evidencereporter');
        }
        $DB->set_field(self::LEARNERS, 'absent', $absent ? 1 : 0, ['sessionid' => $session->id, 'userid' => $userid]);
    }

    /**
     * A comment on one item for one learner: kept with the session, and as the checklist's comment on the item (when
     * the checklist allows teacher comments).
     *
     * @param stdClass $session
     * @param int $userid
     * @param int $itemid
     * @param string $text
     */
    public static function set_comment(stdClass $session, int $userid, int $itemid, string $text): void {
        global $DB, $USER;
        self::require_open($session, $userid);
        $item = self::items((int) $session->cmid)[$itemid] ?? null;
        if (!$item || $item->isheading) {
            throw new \moodle_exception('invalidrecord', 'error', '', 'checklist_item');
        }
        $text = trim($text);
        $now = time();
        $row = $DB->get_record(self::MARKS, ['sessionid' => $session->id, 'userid' => $userid, 'itemid' => $itemid]);
        $old = $row ? trim((string) $row->comment) : '';
        if ($row) {
            $DB->update_record(self::MARKS, (object) ['id' => $row->id, 'comment' => $text === '' ? null : $text,
                'markedby' => (int) $USER->id, 'timemodified' => $now]);
        } else if ($text !== '') {
            $prev = self::checklist_marks((int) $session->cmid, [$userid])[$userid][$itemid] ?? 0;
            $DB->insert_record(self::MARKS, (object) ['sessionid' => $session->id, 'userid' => $userid, 'itemid' => $itemid,
                'mark' => 0, 'prevmark' => $prev, 'comment' => $text, 'markedby' => (int) $USER->id, 'timemodified' => $now]);
        }
        $checklist = self::get_checklist((int) $session->cmid);
        if (!$checklist || empty($checklist->teachercomments)) {
            return;
        }
        $existing = $DB->get_record('checklist_comment', ['itemid' => $itemid, 'userid' => $userid]);
        if ($text === '') {
            // Only take back a comment this session put there.
            if ($existing && $old !== '' && trim((string) $existing->text) === $old) {
                $DB->delete_records('checklist_comment', ['id' => $existing->id]);
            }
        } else if ($existing) {
            $DB->update_record('checklist_comment', (object) ['id' => $existing->id, 'text' => $text,
                'commentby' => (int) $USER->id]);
        } else {
            $DB->insert_record('checklist_comment', (object) ['itemid' => $itemid, 'userid' => $userid,
                'commentby' => (int) $USER->id, 'text' => $text]);
        }
    }

    /**
     * The overall comment on a learner's performance on this occasion.
     *
     * @param stdClass $session
     * @param int $userid
     * @param string $text
     */
    public static function set_overall(stdClass $session, int $userid, string $text): void {
        global $DB, $USER;
        self::require_open($session, $userid);
        $text = trim($text);
        $DB->execute(
            "UPDATE {" . self::LEARNERS . "} SET comment = :comment, commentby = :by, timemodified = :now
              WHERE sessionid = :sessionid AND userid = :userid",
            ['comment' => $text === '' ? null : $text, 'by' => (int) $USER->id, 'now' => time(),
                'sessionid' => $session->id, 'userid' => $userid]
        );
    }

    /**
     * Finish a session, with the assessor's declaration.
     *
     * @param stdClass $session
     */
    public static function finish(stdClass $session): void {
        global $DB;
        self::require_open($session);
        $now = time();
        $DB->update_record(self::TABLE, (object) ['id' => $session->id, 'status' => self::STATUS_FINISHED, 'declared' => 1,
            'timefinished' => $now, 'timemodified' => $now]);
    }

    /**
     * Open a finished session again, to correct it.
     *
     * @param stdClass $session
     */
    public static function reopen(stdClass $session): void {
        global $DB;
        $DB->update_record(self::TABLE, (object) ['id' => $session->id, 'status' => self::STATUS_OPEN, 'declared' => 0,
            'timefinished' => 0, 'timemodified' => time()]);
    }

    /**
     * Throw away an open session nothing has been recorded in yet.
     *
     * @param stdClass $session
     * @return bool Whether it was deleted
     */
    public static function discard(stdClass $session): bool {
        global $DB;
        if (
            (int) $session->status !== self::STATUS_OPEN
                || $DB->record_exists(self::MARKS, ['sessionid' => $session->id])
                || $DB->record_exists_select(self::LEARNERS, 'sessionid = ? AND comment IS NOT NULL', [$session->id])
        ) {
            return false;
        }
        $DB->delete_records(self::LEARNERS, ['sessionid' => $session->id]);
        $DB->delete_records(self::TABLE, ['id' => $session->id]);
        return true;
    }

    /**
     * One cell: the session's mark and comment, and the checklist's mark (e.g. Yes from an earlier occasion).
     *
     * @param stdClass $session
     * @param int $userid
     * @param int $itemid
     * @return stdClass userid, itemid, mark, comment, checklist (the checklist's mark)
     */
    public static function cell(stdClass $session, int $userid, int $itemid): stdClass {
        global $DB;
        $row = $DB->get_record(self::MARKS, ['sessionid' => $session->id, 'userid' => $userid, 'itemid' => $itemid]);
        return (object) ['userid' => $userid, 'itemid' => $itemid, 'mark' => $row ? (int) $row->mark : 0,
            'comment' => $row ? (string) $row->comment : '',
            'checklist' => self::checklist_marks((int) $session->cmid, [$userid])[$userid][$itemid] ?? 0];
    }

    /**
     * Every cell in a session (for refreshing the page after bulk marking).
     *
     * @param stdClass $session
     * @return stdClass[] cells, see {@see cell()}
     */
    public static function cells(stdClass $session): array {
        $learners = self::learners((int) $session->id);
        $marks = self::marks((int) $session->id);
        $checklist = self::checklist_marks((int) $session->cmid, array_keys($learners));
        $cells = [];
        foreach (self::items((int) $session->cmid) as $itemid => $item) {
            if ($item->isheading) {
                continue;
            }
            foreach ($learners as $userid => $learner) {
                $row = $marks[$userid][$itemid] ?? null;
                $cells[] = (object) ['userid' => $userid, 'itemid' => $itemid, 'mark' => $row ? (int) $row->mark : 0,
                    'comment' => $row ? (string) $row->comment : '', 'checklist' => $checklist[$userid][$itemid] ?? 0];
            }
        }
        return $cells;
    }

    /**
     * Sessions on a checklist, newest first.
     *
     * @param int $cmid
     * @return stdClass[]
     */
    public static function sessions(int $cmid): array {
        global $DB;
        return $DB->get_records(self::TABLE, ['cmid' => $cmid], 'observedate DESC, id DESC');
    }

    /**
     * The occasions a learner was observed on (present, with something recorded), oldest first.
     *
     * @param int $cmid
     * @param int $userid
     * @param bool $viewfullnames
     * @return stdClass[] id, date (text), timestamp, setting, observer, observerid, finished, declared, overall (comment),
     *     yes (item texts), no (item texts), comments (item text => comment)
     */
    public static function occasions(int $cmid, int $userid, bool $viewfullnames = true): array {
        global $DB;
        if (!checklist_items::is_installed()) {
            return [];
        }
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $sessions = $DB->get_records_sql(
            "SELECT s.id, s.observedate, s.setting, s.observerid, s.status, s.declared, l.comment AS overall, {$namefields}
               FROM {" . self::TABLE . "} s
               JOIN {" . self::LEARNERS . "} l ON l.sessionid = s.id AND l.userid = :userid AND l.absent = 0
          LEFT JOIN {user} u ON u.id = s.observerid
              WHERE s.cmid = :cmid
           ORDER BY s.observedate, s.id",
            ['cmid' => $cmid, 'userid' => $userid]
        );
        if (!$sessions) {
            return [];
        }
        $items = checklist_mappings::items($cmid);
        [$insql, $params] = $DB->get_in_or_equal(array_keys($sessions), SQL_PARAMS_NAMED);
        $marks = $DB->get_records_select(
            self::MARKS,
            "sessionid {$insql} AND userid = :userid",
            $params + ['userid' => $userid],
            'sessionid, id'
        );
        $result = [];
        foreach ($sessions as $s) {
            $occasion = (object) ['id' => (int) $s->id, 'timestamp' => (int) $s->observedate,
                'date' => userdate($s->observedate, get_string('strftimedate', 'langconfig')),
                'setting' => (string) $s->setting, 'observerid' => (int) $s->observerid,
                'observer' => $s->observerid && isset($s->firstname) ? fullname($s, $viewfullnames) : '',
                'finished' => (int) $s->status === self::STATUS_FINISHED, 'declared' => (bool) $s->declared,
                'overall' => trim((string) $s->overall), 'yes' => [], 'no' => [], 'comments' => []];
            foreach ($marks as $mark) {
                if ((int) $mark->sessionid !== (int) $s->id || !isset($items[$mark->itemid])) {
                    continue;
                }
                $label = $items[$mark->itemid]->number . '. ' . $items[$mark->itemid]->text;
                if ((int) $mark->mark === checklist_items::MARK_YES) {
                    $occasion->yes[] = $label;
                } else if ((int) $mark->mark === checklist_items::MARK_NO) {
                    $occasion->no[] = $label;
                }
                if (trim((string) $mark->comment) !== '') {
                    $occasion->comments[$label] = trim((string) $mark->comment);
                }
            }
            if ($occasion->yes || $occasion->no || $occasion->comments || $occasion->overall !== '') {
                $result[] = $occasion;
            }
        }
        return $result;
    }

    /**
     * One line describing an occasion: "22 Dec 2026, Simulated workplace, observed by Asha Assessor".
     *
     * @param stdClass $occasion From {@see occasions()}
     * @param identity|null $identity
     * @return string
     */
    public static function occasion_label(stdClass $occasion, ?identity $identity = null): string {
        $parts = [$occasion->date];
        if ($occasion->setting !== '') {
            $parts[] = $identity ? $identity->text($occasion->setting) : $occasion->setting;
        }
        if ($occasion->observer !== '') {
            $parts[] = get_string('obsobservedby', 'report_evidencereporter', $identity
                ? $identity->person($occasion->observerid, $occasion->observer) : $occasion->observer);
        }
        return implode(', ', $parts);
    }

    /**
     * The occasions as HTML for the evidence pack's checklist record and the learner's feedback.
     *
     * @param int $cmid
     * @param int $userid
     * @param bool $viewfullnames
     * @param identity|null $identity
     * @param bool $withcomments Include comments (packs without feedback leave them out)
     * @return string HTML ('' when there are none)
     */
    public static function occasions_html(
        int $cmid,
        int $userid,
        bool $viewfullnames,
        ?identity $identity = null,
        bool $withcomments = true
    ): string {
        $occasions = self::occasions($cmid, $userid, $viewfullnames);
        if (!$occasions) {
            return '';
        }
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
        $text = fn($t) => s($identity ? $identity->text($t) : $t);
        $html = '<h3>' . s($str('obsoccasions')) . '</h3><table border="1" cellpadding="4" width="100%"><tr>'
            . '<th bgcolor="#eeeeee" width="30%"><strong>' . s($str('obsoccasion')) . '</strong></th>'
            . '<th bgcolor="#eeeeee" width="35%"><strong>' . s($str('obsseen')) . '</strong></th>'
            . '<th bgcolor="#eeeeee" width="35%"><strong>' . s($str('obsoverall')) . '</strong></th></tr>';
        foreach ($occasions as $o) {
            $seen = ($o->yes ? s($str('obsyeslist', implode('; ', $o->yes))) : '')
                . ($o->no ? ($o->yes ? '<br>' : '') . s($str('obsnolist', implode('; ', $o->no))) : '');
            $comments = '';
            if ($withcomments) {
                $comments = $o->overall !== '' ? $text($o->overall) : '';
                foreach ($o->comments as $label => $comment) {
                    $comments .= ($comments !== '' ? '<br>' : '') . '<em>' . s($label) . ':</em> ' . $text($comment);
                }
            }
            $status = $o->finished ? ($o->declared ? $str('obsdeclared') : '') : $str('obsinprogress');
            $html .= '<tr nobr="true"><td width="30%">' . s(self::occasion_label($o, $identity))
                . ($status !== '' ? '<br><small>' . s($status) . '</small>' : '') . '</td>'
                . '<td width="35%">' . $seen . '</td><td width="35%">' . $comments . '</td></tr>';
        }
        return $html . '</table>';
    }

    /**
     * Progress on each checklist in a course that can be marked by observation: how many learners have every required
     * item marked Yes, who's started without finishing, and when each learner was last observed.
     *
     * @param int $courseid
     * @param int[] $userids The learners to count
     * @return stdClass[] cmid => cm (cm_info), total, complete, started (userid => days since last observed, or null)
     */
    public static function progress(int $courseid, array $userids): array {
        global $DB;
        if (!checklist_items::is_installed() || !$userids) {
            return [];
        }
        $result = [];
        $modinfo = get_fast_modinfo($courseid);
        foreach ($modinfo->get_instances_of('checklist') as $cm) {
            if (!empty($cm->deletioninprogress) || !self::available($cm)) {
                continue;
            }
            $required = array_keys(array_filter(
                checklist_mappings::items((int) $cm->id),
                fn($i) => !$i->isheading && !$i->optional
            ));
            if (!$required) {
                continue;
            }
            [$isql, $iparams] = $DB->get_in_or_equal($required, SQL_PARAMS_NAMED, 'pi');
            [$usql, $uparams] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED, 'pu');
            $yes = $DB->get_records_sql_menu(
                "SELECT userid, COUNT(1)
                   FROM {checklist_check}
                  WHERE item {$isql} AND userid {$usql} AND teachermark = :yes
               GROUP BY userid",
                $iparams + $uparams + ['yes' => checklist_items::MARK_YES]
            );
            $any = $DB->get_records_sql_menu(
                "SELECT userid, COUNT(1)
                   FROM {checklist_check}
                  WHERE item {$isql} AND userid {$usql} AND teachermark > 0
               GROUP BY userid",
                $iparams + $uparams
            );
            $last = $DB->get_records_sql_menu(
                "SELECT l.userid, MAX(s.observedate)
                   FROM {" . self::TABLE . "} s
                   JOIN {" . self::LEARNERS . "} l ON l.sessionid = s.id AND l.absent = 0
                  WHERE s.cmid = :cmid AND l.userid {$usql}
               GROUP BY l.userid",
                $uparams + ['cmid' => $cm->id]
            );
            $progress = (object) ['cm' => $cm, 'total' => count($userids), 'complete' => 0, 'started' => []];
            foreach ($userids as $userid) {
                if ((int) ($yes[$userid] ?? 0) >= count($required)) {
                    $progress->complete++;
                } else if (!empty($any[$userid]) || !empty($last[$userid])) {
                    $since = !empty($last[$userid]) ? (int) $last[$userid] : null;
                    $progress->started[(int) $userid] = $since ? max(0, (int) floor((time() - $since) / DAYSECS)) : null;
                }
            }
            $result[(int) $cm->id] = $progress;
        }
        return $result;
    }

    /**
     * Counts for the marking page and the Marking nudge block: learners started on a checklist but not finished, and
     * how many of them haven't been observed for a while (the marking thresholds).
     *
     * @param int $courseid
     * @param int[] $userids
     * @return stdClass observe, observeamber, observered
     */
    public static function counts(int $courseid, array $userids): stdClass {
        $counts = (object) ['observe' => 0, 'observeamber' => 0, 'observered' => 0];
        foreach (self::progress($courseid, $userids) as $progress) {
            foreach ($progress->started as $days) {
                $counts->observe++;
                if ($days !== null) {
                    $age = marking::age($days);
                    if ($age === marking::AGE_RED) {
                        $counts->observered++;
                    } else if ($age === marking::AGE_AMBER) {
                        $counts->observeamber++;
                    }
                }
            }
        }
        return $counts;
    }

    /**
     * What the Marking nudge block shows on a course page: each checklist the user can observe on, its progress, links
     * to start a session, and the user's unfinished sessions.
     *
     * @param int $courseid
     * @return array[] name, complete, total, groupurl, learnerurl, open (date, group, url)
     */
    public static function course_summary(int $courseid): array {
        global $DB, $USER;
        if (!checklist_items::is_installed()) {
            return [];
        }
        $learners = marking::get_learners($courseid);
        $result = [];
        foreach (self::progress($courseid, array_keys($learners)) as $cmid => $progress) {
            if (!self::can_observe($progress->cm)) {
                continue;
            }
            $open = [];
            foreach (
                $DB->get_records(
                    self::TABLE,
                    ['cmid' => $cmid, 'status' => self::STATUS_OPEN, 'createdby' => $USER->id],
                    'observedate DESC, id DESC'
                ) as $session
            ) {
                $open[] = ['date' => userdate($session->observedate, get_string('strftimedateshort', 'langconfig')),
                    'who' => self::session_who($session),
                    'url' => (new moodle_url('/report/evidencereporter/observe.php', ['session' => $session->id]))->out(false)];
            }
            $url = fn($mode) => (new moodle_url('/report/evidencereporter/observe.php', ['cmid' => $cmid, 'start' => $mode]))
                ->out(false);
            $result[] = ['name' => $progress->cm->get_formatted_name(), 'complete' => $progress->complete,
                'total' => $progress->total, 'groupurl' => $url('group'), 'learnerurl' => $url('learner'),
                'open' => $open, 'hasopen' => (bool) $open];
        }
        return $result;
    }

    /**
     * Who a session observes: the group's name, the learner's name, or "All learners".
     *
     * @param stdClass $session
     * @return string
     */
    public static function session_who(stdClass $session): string {
        global $DB;
        if ($session->userid) {
            $user = \core_user::get_user($session->userid);
            return $user ? fullname($user) : '';
        }
        if ($session->groupid) {
            $name = $DB->get_field('groups', 'name', ['id' => $session->groupid]);
            if ($name !== false) {
                return format_string($name);
            }
        }
        return get_string('obsalllearners', 'report_evidencereporter');
    }

    /**
     * Remove a deleted checklist's sessions.
     *
     * @param int $cmid
     */
    public static function delete_for_activity(int $cmid): void {
        global $DB;
        $ids = $DB->get_fieldset_select(self::TABLE, 'id', 'cmid = ?', [$cmid]);
        if ($ids) {
            [$insql, $params] = $DB->get_in_or_equal($ids);
            $DB->delete_records_select(self::MARKS, "sessionid {$insql}", $params);
            $DB->delete_records_select(self::LEARNERS, "sessionid {$insql}", $params);
            $DB->delete_records_select(self::TABLE, "id {$insql}", $params);
        }
    }
}
