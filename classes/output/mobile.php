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

namespace report_evidencereporter\output;

use report_evidencereporter\local\checklist_items;
use report_evidencereporter\local\marking;
use report_evidencereporter\local\observations;

/**
 * Moodle app: observe learners on checklists. A course tab lists the checklists with their progress, open sessions
 * and a form to start one; a session shows one item at a time with every learner under it (big Yes and No buttons,
 * comments, absent), or one learner with every item and their overall comments. Each tap calls
 * report_evidencereporter_observe_update and refreshes.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mobile {
    /**
     * Show the tab only in courses where the user can observe on a checklist.
     *
     * @param array $args
     * @return array
     */
    public static function mobile_init(array $args): array {
        $courses = [];
        if (checklist_items::is_installed()) {
            foreach (array_keys(marking::get_my_courses()) as $courseid) {
                foreach (get_fast_modinfo($courseid)->get_instances_of('checklist') as $cm) {
                    if ($cm->uservisible && observations::can_observe($cm)) {
                        $courses[] = (int) $courseid;
                        break;
                    }
                }
            }
        }
        return ['templates' => [], 'javascript' => '', 'otherdata' => '', 'restrict' => ['courses' => $courses]];
    }

    /**
     * The course tab: each checklist with its progress, open sessions to continue, and starting a session.
     *
     * @param array $args courseid
     * @return array
     */
    public static function mobile_course_view(array $args): array {
        global $DB, $OUTPUT, $USER;
        $courseid = (int) $args['courseid'];
        require_login($courseid, false, null, false, true);
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
        $learners = marking::get_learners($courseid);
        $checklists = [];
        $otherdata = [];
        foreach (observations::progress($courseid, array_keys($learners)) as $cmid => $progress) {
            $cm = $progress->cm;
            if (!$cm->uservisible || !observations::can_observe($cm)) {
                continue;
            }
            $open = [];
            foreach (
                $DB->get_records(
                    observations::TABLE,
                    ['cmid' => $cmid, 'status' => observations::STATUS_OPEN],
                    'observedate DESC, id DESC'
                ) as $session
            ) {
                try {
                    observations::require_session($session, $cm);
                } catch (\moodle_exception $e) {
                    continue;
                }
                $label = userdate($session->observedate, get_string('strftimedatefullshort', 'langconfig')) . ' · '
                    . observations::session_who($session);
                $open[] = ['id' => (int) $session->id, 'label' => $label,
                    'mine' => (int) $session->createdby === (int) $USER->id];
            }
            $groups = [];
            foreach (observations::group_options($cm) as $id => $name) {
                $groups[] = ['id' => $id, 'name' => $name];
            }
            $people = [];
            foreach ($learners as $userid => $learner) {
                $people[] = ['id' => (int) $userid, 'name' => fullname($learner)];
            }
            $checklists[] = ['cmid' => $cmid, 'name' => $cm->get_formatted_name(),
                'progress' => $str('obsmobileprogress', (object) ['complete' => $progress->complete,
                    'total' => $progress->total]),
                'open' => $open, 'hasopen' => (bool) $open, 'groups' => $groups, 'learners' => $people,
                'haslearners' => (bool) $people];
            $otherdata['g' . $cmid] = (string) $groups[0]['id'];
            $otherdata['l' . $cmid] = $people ? (string) $people[0]['id'] : '';
            $otherdata['d' . $cmid] = date('Y-m-d');
            $otherdata['s' . $cmid] = '';
        }
        return [
            'templates' => [['id' => 'main', 'html' => $OUTPUT->render_from_template(
                'report_evidencereporter/mobile_course',
                ['checklists' => $checklists, 'haschecklists' => (bool) $checklists]
            )]],
            'javascript' => '',
            'otherdata' => $otherdata,
        ];
    }

    /**
     * A session: one item with every learner (item mode), or one learner with every item (learner mode).
     *
     * @param array $args sessionid, itemid (item mode), userid (learner mode)
     * @return array
     */
    public static function mobile_session_view(array $args): array {
        global $OUTPUT;
        $session = observations::get_session((int) $args['sessionid']);
        [$course, $cm] = get_course_and_cm_from_cmid($session->cmid, 'checklist');
        require_login($course, false, $cm, false, true);
        observations::require_session($session, $cm);
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
        $open = (int) $session->status === observations::STATUS_OPEN;
        $learners = observations::learners((int) $session->id);
        $marks = observations::marks((int) $session->id);
        $current = observations::checklist_marks((int) $session->cmid, array_keys($learners));
        $items = [];
        $heading = '';
        foreach (observations::items((int) $session->cmid) as $item) {
            if ($item->isheading) {
                $heading = $item->text;
                continue;
            }
            $label = preg_replace('/^\s*' . $item->number . '\s*[.):-]\s*/u', '', $item->text);
            $items[$item->id] = ['id' => $item->id, 'number' => $item->number, 'text' => $label !== '' ? $label : $item->text,
                'heading' => $heading, 'disabled' => $item->disabled, 'competencies' => implode('; ', $item->competencies)];
        }
        $otherdata = [];
        $cell = function (int $userid, int $itemid) use ($marks, $current, &$otherdata, $session, $open): array {
            $row = $marks[$userid][$itemid] ?? null;
            $mark = $row ? (int) $row->mark : 0;
            $otherdata['c' . $userid . '_' . $itemid] = $row ? (string) $row->comment : '';
            return ['sessionid' => (int) $session->id, 'userid' => $userid, 'itemid' => $itemid, 'open' => $open,
                'yes' => $mark === checklist_items::MARK_YES, 'no' => $mark === checklist_items::MARK_NO,
                'yesmark' => $mark === checklist_items::MARK_YES ? 0 : checklist_items::MARK_YES,
                'nomark' => $mark === checklist_items::MARK_NO ? 0 : checklist_items::MARK_NO,
                'earlier' => $mark === 0 && ($current[$userid][$itemid] ?? 0) === checklist_items::MARK_YES,
                'key' => 'c' . $userid . '_' . $itemid];
        };
        $data = ['sessionid' => (int) $session->id, 'open' => $open, 'finished' => !$open,
            'title' => $cm->get_formatted_name(),
            'subtitle' => userdate($session->observedate, get_string('strftimedate', 'langconfig'))
                . ($session->setting !== '' ? ' · ' . $session->setting : '') . ' · ' . observations::session_who($session),
            'declaration' => $str('obsdeclaration'),
            'finishedon' => $session->timefinished ? userdate($session->timefinished) : ''];
        $userid = (int) ($args['userid'] ?? 0) ?: (int) $session->userid;
        if ($userid && isset($learners[$userid])) {
            // One learner: every item, item comments and overall comments.
            $learner = $learners[$userid];
            $data['learnermode'] = true;
            $data['learner'] = ['userid' => $userid, 'name' => fullname($learner->user), 'absent' => $learner->absent,
                'absentmark' => $learner->absent ? 0 : 1, 'key' => 'o' . $userid];
            $otherdata['o' . $userid] = $learner->comment;
            $data['items'] = [];
            foreach ($items as $itemid => $item) {
                $data['items'][] = $item + ['cell' => $cell($userid, $itemid)];
            }
        } else if ($items) {
            // One item at a time, every learner under it.
            $ids = array_keys($items);
            $itemid = (int) ($args['itemid'] ?? 0);
            $itemid = isset($items[$itemid]) ? $itemid : (int) reset($ids);
            $pos = array_search($itemid, $ids);
            $data['itemmode'] = true;
            $data['item'] = $items[$itemid] + [
                'position' => $str('obsitemof', (object) ['n' => $pos + 1, 'total' => count($ids)]),
                'previd' => $pos > 0 ? $ids[$pos - 1] : null,
                'nextid' => $pos < count($ids) - 1 ? $ids[$pos + 1] : null,
            ];
            $data['learners'] = [];
            foreach ($learners as $uid => $learner) {
                $data['learners'][] = ['userid' => $uid, 'name' => fullname($learner->user), 'absent' => $learner->absent,
                    'absentmark' => $learner->absent ? 0 : 1, 'cell' => $cell($uid, $itemid)];
            }
            $data['itemlist'] = array_map(fn($i) => ['id' => $i['id'], 'label' => $i['number'] . '. ' . $i['text'],
                'current' => $i['id'] === $itemid], array_values($items));
        }
        return [
            'templates' => [['id' => 'main', 'html' => $OUTPUT->render_from_template(
                'report_evidencereporter/mobile_session',
                $data
            )]],
            'javascript' => '',
            'otherdata' => $otherdata,
        ];
    }
}
