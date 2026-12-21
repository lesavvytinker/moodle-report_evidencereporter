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
 * Checklist items mapped to competencies: which item shows which criterion, the way Question competencies maps quiz
 * questions. The mapping is Evidence Reporter's own (the Checklist plugin is an add-on whose edit page we don't change),
 * set on a page of its own from the checklist's More menu.
 *
 * Like question mappings, it records coverage and evidence only: ticking an item never rates the competency. The
 * checklist activity is still linked to the competencies in its settings; an item mapped to a competency the checklist
 * isn't linked to is flagged, as is a competency the checklist is linked to that no item shows.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class checklist_mappings {
    /** @var string Table. */
    public const TABLE = 'report_evidencereporter_clmap';

    /** @var string Capability to map items: the one Moodle asks for to link competencies to activities. */
    public const CAPABILITY = 'moodle/competency:coursecompetencymanage';

    /**
     * Whether checklists can be mapped here (the Checklist plugin is installed).
     *
     * @return bool
     */
    public static function is_available(): bool {
        return checklist_items::is_installed();
    }

    /**
     * A checklist's items, in order (the checklist's own items: not learners' own, not hidden).
     *
     * @param int $cmid
     * @return stdClass[] id, number (items that aren't headings, counted from 1; 0 for headings), text, isheading,
     *     optional
     */
    public static function items(int $cmid): array {
        global $DB;
        if (!self::is_available()) {
            return [];
        }
        $rows = $DB->get_records_sql(
            "SELECT i.id, i.displaytext, i.itemoptional
               FROM {checklist_item} i
               JOIN {course_modules} cm ON cm.instance = i.checklist
               JOIN {modules} m ON m.id = cm.module AND m.name = 'checklist'
              WHERE cm.id = :cmid AND i.userid = 0 AND i.hidden = 0
           ORDER BY i.position, i.id",
            ['cmid' => $cmid]
        );
        $items = [];
        $n = 0;
        foreach ($rows as $row) {
            $isheading = (int) $row->itemoptional === checklist_items::ITEM_HEADING;
            $items[(int) $row->id] = (object) [
                'id' => (int) $row->id,
                'number' => $isheading ? 0 : ++$n,
                'text' => format_string($row->displaytext, true, ['escape' => false]),
                'isheading' => $isheading,
                'optional' => (int) $row->itemoptional === 1,
            ];
        }
        return $items;
    }

    /**
     * The competencies each item of a checklist is mapped to.
     *
     * @param int $cmid
     * @return array itemid => competencyid[]
     */
    public static function get_for_cm(int $cmid): array {
        global $DB;
        $result = [];
        foreach ($DB->get_records(self::TABLE, ['cmid' => $cmid], 'itemid, id', 'id, itemid, competencyid') as $row) {
            $result[(int) $row->itemid][] = (int) $row->competencyid;
        }
        return $result;
    }

    /**
     * Set the competencies one item is mapped to (replacing what it had).
     *
     * @param int $cmid
     * @param int $itemid
     * @param int[] $competencyids
     */
    public static function set_item(int $cmid, int $itemid, array $competencyids): void {
        global $DB, $USER;
        if (!isset(self::items($cmid)[$itemid])) {
            throw new \moodle_exception('invalidrecord', 'error', '', 'checklist_item');
        }
        $competencyids = array_values(array_unique(array_filter(array_map('intval', $competencyids))));
        $current = $DB->get_records_menu(self::TABLE, ['itemid' => $itemid], '', 'competencyid, id');
        foreach ($current as $competencyid => $id) {
            if (!in_array((int) $competencyid, $competencyids, true)) {
                $DB->delete_records(self::TABLE, ['id' => $id]);
            }
        }
        foreach ($competencyids as $competencyid) {
            if (!isset($current[$competencyid])) {
                $DB->insert_record(self::TABLE, (object) ['cmid' => $cmid, 'itemid' => $itemid,
                    'competencyid' => $competencyid, 'usermodified' => (int) $USER->id, 'timecreated' => time()]);
            }
        }
    }

    /**
     * The course's competencies, as options for mapping ("ID number name"), in framework order.
     *
     * @param int $courseid
     * @return string[] competencyid => label
     */
    public static function course_options(int $courseid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT c.id, c.idnumber, c.shortname
               FROM {competency_coursecomp} cc
               JOIN {competency} c ON c.id = cc.competencyid
              WHERE cc.courseid = :courseid
           ORDER BY c.competencyframeworkid, c.path, c.sortorder, c.id",
            ['courseid' => $courseid]
        );
        $options = [];
        foreach ($rows as $row) {
            $options[(int) $row->id] = self::label($row);
        }
        return $options;
    }

    /**
     * A competency's label: ID number and name.
     *
     * @param stdClass $competency id, idnumber, shortname
     * @return string
     */
    public static function label(stdClass $competency): string {
        return trim($competency->idnumber . ' ' . format_string($competency->shortname));
    }

    /**
     * Labels of competencies, by id.
     *
     * @param int[] $ids
     * @return string[]
     */
    public static function labels(array $ids): array {
        global $DB;
        if (!$ids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values(array_unique($ids)));
        return array_map(fn($c) => self::label($c), $DB->get_records_select(
            'competency',
            "id {$insql}",
            $params,
            '',
            'id, idnumber, shortname'
        ));
    }

    /**
     * What doesn't add up for a checklist: items mapped to competencies the checklist isn't linked to, and
     * competencies it's linked to that no item shows.
     *
     * @param int $cmid
     * @return stdClass {notlinked: competencyid => itemid[], unmapped: competencyid[]}
     */
    public static function checks(int $cmid): stdClass {
        global $DB;
        $linked = array_map('intval', $DB->get_fieldset_select('competency_modulecomp', 'competencyid', 'cmid = ?', [$cmid]));
        $items = self::items($cmid);
        $mapped = [];
        foreach (self::get_for_cm($cmid) as $itemid => $ids) {
            if (!isset($items[$itemid])) {
                continue;
            }
            foreach ($ids as $id) {
                $mapped[$id][] = $itemid;
            }
        }
        $notlinked = array_diff_key($mapped, array_flip($linked));
        $unmapped = $mapped ? array_values(array_diff($linked, array_keys($mapped))) : [];
        return (object) ['notlinked' => $notlinked, 'unmapped' => $unmapped];
    }

    /**
     * Mapped items in a course, for the mapping matrix: "Item 3" by checklist and competency.
     *
     * @param int $courseid
     * @param int[] $competencyids
     * @return array cmid => competencyid => string[]
     */
    public static function for_matrix(int $courseid, array $competencyids): array {
        global $DB;
        if (!self::is_available() || !$competencyids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($competencyids, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT m.id, m.cmid, m.itemid, m.competencyid
               FROM {" . self::TABLE . "} m
               JOIN {course_modules} cm ON cm.id = m.cmid AND cm.deletioninprogress = 0
              WHERE cm.course = :courseid AND m.competencyid {$insql}",
            ['courseid' => $courseid] + $params
        );
        $result = [];
        $items = [];
        foreach ($rows as $row) {
            $items[(int) $row->cmid] ??= self::items((int) $row->cmid);
            $item = $items[(int) $row->cmid][(int) $row->itemid] ?? null;
            if ($item && !$item->isheading) {
                $result[(int) $row->cmid][(int) $row->competencyid][$item->number] = get_string(
                    'mmchecklistitem',
                    'report_evidencereporter',
                    $item->number
                );
            }
        }
        foreach ($result as &$bycomp) {
            foreach ($bycomp as &$labels) {
                ksort($labels);
                $labels = array_values($labels);
            }
        }
        return $result;
    }

    /**
     * Competencies a learner has marked or commented mapped items in (that the current user may see).
     *
     * @param int $userid
     * @return int[]
     */
    public static function get_competencyids(int $userid): array {
        return array_keys(self::get_for_user($userid, null, false));
    }

    /**
     * A learner's mapped checklist items, by competency and checklist: each item's mark, who marked it, when, and the
     * comments on it. Only checklists the learner has a mark or comment in, in courses the current user may see.
     *
     * @param int $userid
     * @param int[]|null $competencyids Null for all
     * @param bool $viewfullnames
     * @return array competencyid => stdClass[] groups: cmid, courseid, activity, notlinked (bool), flags string[], url,
     *     items stdClass[] (number, text, mark, met (bool), markedby, when, comments string[]), occasions string[] (when
     *     the learner was observed, with the overall comments)
     */
    public static function get_for_user(int $userid, ?array $competencyids, bool $viewfullnames): array {
        global $DB;
        if (!self::is_available() || $competencyids === []) {
            return [];
        }
        $sql = "SELECT m.id, m.cmid, m.itemid, m.competencyid, cm.course,
                       CASE WHEN mc.id IS NULL THEN 0 ELSE 1 END AS linked
                  FROM {" . self::TABLE . "} m
                  JOIN {course_modules} cm ON cm.id = m.cmid AND cm.deletioninprogress = 0
                  JOIN {competency} c ON c.id = m.competencyid
             LEFT JOIN {competency_modulecomp} mc ON mc.cmid = m.cmid AND mc.competencyid = m.competencyid
                 WHERE EXISTS (SELECT 1 FROM {checklist_item} ci
                                 JOIN {checklist_check} cc ON cc.item = ci.id
                                WHERE ci.checklist = cm.instance AND cc.userid = :u1
                                  AND (cc.teachermark > 0 OR cc.usertimestamp > 0))";
        $params = ['u1' => $userid];
        if ($competencyids !== null) {
            [$insql, $inparams] = $DB->get_in_or_equal($competencyids, SQL_PARAMS_NAMED, 'cc');
            $sql .= " AND m.competencyid {$insql}";
            $params += $inparams;
        }
        if ($access = access::get_sql((string) $userid, 'cm.course')) {
            $sql .= ' AND ' . $access[0];
            $params += $access[1];
        }
        $rows = $DB->get_records_sql($sql . ' ORDER BY m.cmid, m.competencyid', $params);
        if (!$rows) {
            return [];
        }

        $competency = \core_text::strtolower(terms::get('competency'));
        $checklists = [];
        $groups = [];
        foreach ($rows as $row) {
            $cmid = (int) $row->cmid;
            if (!array_key_exists($cmid, $checklists)) {
                $checklists[$cmid] = checklist_items::get_for_user($cmid, $userid, $viewfullnames);
                $checklists[$cmid] = $checklists[$cmid] ? self::by_item($cmid, $checklists[$cmid]) : null;
            }
            $checklist = $checklists[$cmid];
            if (!$checklist || !isset($checklist->items[(int) $row->itemid])) {
                continue;
            }
            $key = $row->competencyid . ':' . $cmid;
            if (!isset($groups[$key])) {
                try {
                    $cm = get_fast_modinfo((int) $row->course)->get_cm($cmid);
                    $activity = $cm->get_formatted_name();
                } catch (\Throwable $e) {
                    $activity = '';
                }
                $groups[$key] = (object) [
                    'competencyid' => (int) $row->competencyid,
                    'cmid' => $cmid,
                    'courseid' => (int) $row->course,
                    'activity' => $activity,
                    'notlinked' => !(int) $row->linked,
                    'flags' => (int) $row->linked ? [] : [get_string(
                        'clflag_notlinked',
                        'report_evidencereporter',
                        $competency
                    )],
                    'url' => checklist_items::url($cmid, $userid)->out(false),
                    'items' => [],
                    'occasions' => array_map(
                        fn($o) => observations::occasion_label($o) . ($o->overall !== '' ? ': ' . $o->overall : ''),
                        observations::occasions($cmid, $userid, $viewfullnames)
                    ),
                ];
            }
            $groups[$key]->items[] = $checklist->items[(int) $row->itemid];
        }
        $result = [];
        foreach ($groups as $group) {
            usort($group->items, fn($a, $b) => $a->number <=> $b->number);
            $result[$group->competencyid][] = $group;
        }
        return $result;
    }

    /**
     * A learner's checklist, keyed by item, with each item's number, mark and comments ready to show.
     *
     * @param int $cmid
     * @param stdClass $checklist From {@see checklist_items::get_for_user()}
     * @return stdClass {marking, items: itemid => stdClass}
     */
    private static function by_item(int $cmid, stdClass $checklist): stdClass {
        $numbers = self::items($cmid);
        $items = [];
        foreach ($checklist->items as $item) {
            $itemid = (int) $item->id;
            if (!isset($numbers[$itemid]) || $numbers[$itemid]->isheading) {
                continue;
            }
            $marking = (int) $checklist->marking;
            $met = $marking === checklist_items::MARKING_STUDENT ? $item->studentchecked
                : $item->teachermark === checklist_items::MARK_YES;
            $mark = checklist_items::mark($item, $marking);
            $time = $marking === checklist_items::MARKING_STUDENT ? $item->studenttime : $item->teachertime;
            $items[$itemid] = (object) [
                'number' => $numbers[$itemid]->number,
                'text' => $numbers[$itemid]->text,
                'mark' => $mark !== '' ? $mark : get_string('clnotyet', 'report_evidencereporter'),
                'met' => (bool) $met,
                'markedby' => $marking === checklist_items::MARKING_STUDENT ? '' : (string) $item->teacher,
                'when' => $time ? dates::datetime((int) $time) : '',
                'comments' => array_map(
                    fn($c) => ($c->author !== '' ? $c->author . ': ' : '') . $c->text,
                    $item->comments
                ),
            ];
        }
        return (object) ['marking' => (int) $checklist->marking, 'items' => $items];
    }

    /**
     * Groups ready for the summary template.
     *
     * @param stdClass[] $groups From {@see get_for_user()}
     * @return array[]
     */
    public static function export(array $groups): array {
        return array_map(function (stdClass $group): array {
            $data = (array) $group;
            $data['flags'] = array_map(fn($flag) => ['text' => $flag], $group->flags);
            $data['occasions'] = array_map(fn($o) => ['text' => $o], $group->occasions ?? []);
            $data['hasoccasions'] = !empty($group->occasions);
            $data['items'] = array_map(function (stdClass $item): array {
                $i = (array) $item;
                $i['comments'] = array_map(fn($c) => ['text' => $c], $item->comments);
                return $i;
            }, $group->items);
            return $data;
        }, $groups);
    }

    /**
     * Remove a checklist's mappings (when the activity is deleted).
     *
     * @param int $cmid
     */
    public static function delete_for_activity(int $cmid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['cmid' => $cmid]);
    }
}
