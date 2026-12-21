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
        global $DB, $USER;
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

    /** @var string Web service call attributes: always fresh, then refresh the screen. */
    private const CALL = 'core-site-plugins-call-ws name="report_evidencereporter_observe_update" '
        . '[preSets]="{getFromCache: 0, saveToCache: 0}" refreshOnSuccess="true"';

    /**
     * A string from the plugin, escaped.
     *
     * @param string $key
     * @param mixed $a
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return s(get_string($key, 'report_evidencereporter', $a));
    }

    /**
     * The course tab: each checklist's progress, sessions in progress, and starting a session.
     *
     * @param array[] $checklists
     * @return string The app's Ionic markup
     */
    private static function course_html(array $checklists): string {
        if (!$checklists) {
            return '<ion-item><ion-label class="ion-text-wrap">' . self::str('obsmobilenone') . '</ion-label></ion-item>';
        }
        $start = 'core-site-plugins-call-ws name="report_evidencereporter_observe_start" '
            . '[preSets]="{getFromCache: 0, saveToCache: 0}" refreshOnSuccess="true"';
        $html = '';
        foreach ($checklists as $c) {
            $cmid = (int) $c['cmid'];
            $html .= '<ion-card><ion-card-header><ion-card-title>' . s($c['name']) . '</ion-card-title>'
                . '<ion-card-subtitle>' . s($c['progress']) . '</ion-card-subtitle></ion-card-header><ion-card-content>';
            if ($c['open']) {
                $html .= '<ion-list><ion-list-header><ion-label>' . self::str('obsmobileopen') . '</ion-label></ion-list-header>';
                foreach ($c['open'] as $o) {
                    $html .= '<ion-item button detail="true" core-site-plugins-new-content component="report_evidencereporter" '
                        . 'method="mobile_session_view" [args]="{sessionid: ' . (int) $o['id'] . '}" title="' . s($c['name'])
                        . '"><ion-label class="ion-text-wrap">' . s($o['label']) . '</ion-label></ion-item>';
                }
                $html .= '</ion-list>';
            }
            $options = fn(array $list) => implode('', array_map(fn($o) => '<ion-select-option value="' . (int) $o['id']
                . '">' . s($o['name']) . '</ion-select-option>', $list));
            $html .= '<ion-list><ion-list-header><ion-label>' . self::str('obsstartgroup') . '</ion-label></ion-list-header>'
                . '<ion-item><ion-label position="stacked">' . self::str('obsgroup') . '</ion-label>'
                . '<ion-select [(ngModel)]="CONTENT_OTHERDATA.g' . $cmid . '" interface="action-sheet">'
                . $options($c['groups']) . '</ion-select></ion-item>'
                . '<ion-item><ion-label position="stacked">' . self::str('obsdate') . '</ion-label>'
                . '<ion-input type="date" [(ngModel)]="CONTENT_OTHERDATA.d' . $cmid . '"></ion-input></ion-item>'
                . '<ion-item><ion-label position="stacked">' . self::str('obssetting') . '</ion-label>'
                . '<ion-input type="text" [(ngModel)]="CONTENT_OTHERDATA.s' . $cmid . '"></ion-input></ion-item></ion-list>'
                . '<ion-button expand="block" ' . $start . ' [params]="{cmid: ' . $cmid . ', groupid: CONTENT_OTHERDATA.g'
                . $cmid . ', userid: 0, observedate: CONTENT_OTHERDATA.d' . $cmid . ', setting: CONTENT_OTHERDATA.s' . $cmid
                . '}">' . self::str('obsmobilestartgroup') . '</ion-button>';
            if ($c['learners']) {
                $html .= '<ion-list><ion-list-header><ion-label>' . self::str('obsstartlearner')
                    . '</ion-label></ion-list-header><ion-item><ion-label position="stacked">' . self::str('obslearner')
                    . '</ion-label><ion-select [(ngModel)]="CONTENT_OTHERDATA.l' . $cmid . '" interface="action-sheet">'
                    . $options($c['learners']) . '</ion-select></ion-item></ion-list>'
                    . '<ion-button expand="block" fill="outline" ' . $start . ' [params]="{cmid: ' . $cmid
                    . ', groupid: 0, userid: CONTENT_OTHERDATA.l' . $cmid . ', observedate: CONTENT_OTHERDATA.d' . $cmid
                    . ', setting: CONTENT_OTHERDATA.s' . $cmid . '}">' . self::str('obsmobilestartlearner') . '</ion-button>';
            }
            $html .= '<p class="ion-text-wrap">' . self::str('obsmobilestarthelp') . '</p></ion-card-content></ion-card>';
        }
        return '<div class="report-evidencereporter-observe">' . $html . '</div>';
    }

    /**
     * Big Yes and No buttons for one learner and item, and their comment.
     *
     * @param array $cell From mobile_session_view()
     * @return string
     */
    private static function cell_html(array $cell): string {
        $disabled = $cell['open'] ? '' : ' disabled="true"';
        $params = fn(int $mark) => '[params]="{sessionid: ' . $cell['sessionid'] . ', action: \'set\', userid: '
            . $cell['userid'] . ', itemid: ' . $cell['itemid'] . ', mark: ' . $mark . '}"';
        $html = '<ion-grid><ion-row><ion-col><ion-button expand="block" size="large" color="success" fill="'
            . ($cell['yes'] ? 'solid' : 'outline') . '"' . $disabled . ' ' . self::CALL . ' ' . $params($cell['yesmark'])
            . '>✓ ' . s(get_string('yes')) . '</ion-button></ion-col><ion-col><ion-button expand="block" size="large" '
            . 'color="danger" fill="' . ($cell['no'] ? 'solid' : 'outline') . '"' . $disabled . ' ' . self::CALL . ' '
            . $params($cell['nomark']) . '>✗ ' . s(get_string('no')) . '</ion-button></ion-col></ion-row></ion-grid>'
            . '<ion-item><ion-label position="stacked">' . self::str('comment') . '</ion-label>'
            . '<ion-textarea auto-grow="true" [(ngModel)]="CONTENT_OTHERDATA.' . $cell['key'] . '"'
            . ($cell['open'] ? '' : ' readonly="true"') . '></ion-textarea></ion-item>';
        if ($cell['open']) {
            $html .= '<ion-button size="small" fill="clear" ' . self::CALL . ' [params]="{sessionid: ' . $cell['sessionid']
                . ', action: \'comment\', userid: ' . $cell['userid'] . ', itemid: ' . $cell['itemid']
                . ', text: CONTENT_OTHERDATA.' . $cell['key'] . '}">' . self::str('obsmobilesavecomment') . '</ion-button>';
        }
        return $html;
    }

    /**
     * Absent, or Mark present.
     *
     * @param array $data
     * @param array $learner userid, absent, absentmark
     * @param string $extra More attributes
     * @return string
     */
    private static function absent_html(array $data, array $learner, string $extra = 'size="small" fill="clear"'): string {
        if (!$data['open']) {
            return '';
        }
        return '<ion-button ' . $extra . ' color="medium" ' . self::CALL . ' [params]="{sessionid: ' . $data['sessionid']
            . ', action: \'absent\', userid: ' . $learner['userid'] . ', mark: ' . $learner['absentmark'] . '}">'
            . self::str($learner['absent'] ? 'obsmobilepresent' : 'obsabsent') . '</ion-button>';
    }

    /**
     * A session: one item with every learner, or one learner with every item.
     *
     * @param array $data From mobile_session_view()
     * @return string The app's Ionic markup
     */
    private static function session_html(array $data): string {
        $sid = (int) $data['sessionid'];
        $nav = fn(string $args, string $label, string $extra = '') => '<ion-button expand="block" fill="clear" '
            . 'core-site-plugins-new-content component="report_evidencereporter" method="mobile_session_view" '
            . '[args]="{sessionid: ' . $sid . ', ' . $args . '}" [samePage]="true"' . $extra . '>' . $label . '</ion-button>';
        $html = '<ion-item lines="none"><ion-label class="ion-text-wrap"><h2>' . s($data['title']) . '</h2><p>'
            . s($data['subtitle']) . '</p></ion-label></ion-item>';
        if ($data['finished']) {
            $html .= '<ion-item lines="none" color="success"><ion-label class="ion-text-wrap">'
                . self::str('obsfinishedbanner', $data['finishedon']) . '</ion-label></ion-item>';
        }
        if (!empty($data['itemmode'])) {
            $item = $data['item'];
            $html .= '<ion-card><ion-card-header>'
                . ($item['heading'] !== '' ? '<ion-card-subtitle>' . s($item['heading']) . '</ion-card-subtitle>' : '')
                . '<ion-card-title>' . (int) $item['number'] . '. ' . s($item['text']) . '</ion-card-title></ion-card-header>'
                . '<ion-card-content>'
                . ($item['competencies'] !== '' ? '<p class="ion-text-wrap">' . s($item['competencies']) . '</p>' : '')
                . '<p>' . s($item['position']) . '</p>';
            if ($data['open'] && !$item['disabled']) {
                $html .= '<ion-button expand="block" fill="outline" color="success" ' . self::CALL
                    . ' [params]="{sessionid: ' . $sid . ', action: \'item\', itemid: ' . (int) $item['id'] . '}">'
                    . self::str('obsallpresentyes') . '</ion-button>';
            }
            $html .= '</ion-card-content></ion-card><ion-grid><ion-row><ion-col>'
                . ($item['previd'] ? $nav('itemid: ' . (int) $item['previd'], '← ' . s(get_string('previous'))) : '')
                . '</ion-col><ion-col>'
                . ($item['nextid'] ? $nav('itemid: ' . (int) $item['nextid'], s(get_string('next')) . ' →') : '')
                . '</ion-col></ion-row></ion-grid><ion-list>';
            foreach ($data['learners'] as $learner) {
                $html .= '<ion-item lines="full"><ion-label class="ion-text-wrap"><h3>' . s($learner['name']) . '</h3>'
                    . ($learner['absent'] ? '<p>' . self::str('obsabsent') . '</p>' : '')
                    . ($learner['cell']['earlier'] ? '<p>' . self::str('obsseenearlier') . '</p>' : '')
                    . '</ion-label></ion-item>'
                    . ($learner['absent'] || $item['disabled'] ? '' : self::cell_html($learner['cell']))
                    . '<ion-button size="small" fill="clear" core-site-plugins-new-content component="report_evidencereporter" '
                    . 'method="mobile_session_view" [args]="{sessionid: ' . $sid . ', userid: ' . (int) $learner['userid']
                    . '}" title="' . s($learner['name']) . '">' . self::str('obsmobilelearner') . '</ion-button>'
                    . self::absent_html($data, $learner);
            }
            $html .= '</ion-list><ion-list><ion-list-header><ion-label>' . self::str('obsitems')
                . '</ion-label></ion-list-header>';
            foreach ($data['itemlist'] as $i) {
                $label = s($i['label']);
                $html .= '<ion-item button detail="false" core-site-plugins-new-content component="report_evidencereporter" '
                    . 'method="mobile_session_view" [args]="{sessionid: ' . $sid . ', itemid: ' . (int) $i['id']
                    . '}" [samePage]="true"><ion-label class="ion-text-wrap">'
                    . ($i['current'] ? '<strong>' . $label . '</strong>' : $label) . '</ion-label></ion-item>';
            }
            $html .= '</ion-list>';
        }
        if (!empty($data['learnermode'])) {
            $learner = $data['learner'];
            $html .= '<ion-item lines="none"><ion-label class="ion-text-wrap"><h2>' . s($learner['name']) . '</h2>'
                . ($learner['absent'] ? '<p>' . self::str('obsabsent') . '</p>' : '') . '</ion-label>'
                . self::absent_html($data, $learner, 'slot="end" fill="outline"') . '</ion-item><ion-list>';
            foreach ($data['items'] as $item) {
                $html .= '<ion-item lines="none"><ion-label class="ion-text-wrap">'
                    . ($item['heading'] !== '' ? '<p>' . s($item['heading']) . '</p>' : '')
                    . '<h3>' . (int) $item['number'] . '. ' . s($item['text']) . '</h3>'
                    . ($item['competencies'] !== '' ? '<p>' . s($item['competencies']) . '</p>' : '')
                    . ($item['cell']['earlier'] ? '<p>' . self::str('obsseenearlier') . '</p>' : '')
                    . '</ion-label></ion-item>'
                    . ($learner['absent'] || $item['disabled'] ? '' : self::cell_html($item['cell']));
            }
            $html .= '</ion-list><ion-item><ion-label position="stacked">' . self::str('obsoverall') . '</ion-label>'
                . '<ion-textarea auto-grow="true" [(ngModel)]="CONTENT_OTHERDATA.' . $learner['key'] . '"'
                . ($data['open'] ? '' : ' readonly="true"') . '></ion-textarea></ion-item>';
            if ($data['open']) {
                $html .= '<ion-button expand="block" fill="outline" ' . self::CALL . ' [params]="{sessionid: ' . $sid
                    . ', action: \'overall\', userid: ' . (int) $learner['userid'] . ', text: CONTENT_OTHERDATA.'
                    . $learner['key'] . '}">' . self::str('obsmobilesaveoverall') . '</ion-button>';
            }
        }
        if ($data['open']) {
            $html .= '<ion-button expand="block" ' . self::CALL . ' [params]="{sessionid: ' . $sid
                . ', action: \'finish\', mark: 1}" confirmMessage="' . s($data['declaration']) . '">'
                . self::str('obsfinish') . '</ion-button>';
        } else {
            $html .= '<ion-button expand="block" fill="outline" ' . self::CALL . ' [params]="{sessionid: ' . $sid
                . ', action: \'reopen\'}">' . self::str('obsreopen') . '</ion-button>';
        }
        return '<div class="report-evidencereporter-observe">' . $html . '</div>';
    }
}
