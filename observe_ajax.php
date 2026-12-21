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
 * Saves each tap in an observation session (see observe.php and observe.js), and returns the cells that changed.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require(__DIR__ . '/../../config.php');

use report_evidencereporter\local\checklist_items;
use report_evidencereporter\local\observations;

$sessionid = required_param('session', PARAM_INT);
$action = required_param('action', PARAM_ALPHA);
$userid = optional_param('userid', 0, PARAM_INT);
$itemid = optional_param('itemid', 0, PARAM_INT);

$session = observations::get_session($sessionid);
[$course, $cm] = get_course_and_cm_from_cmid($session->cmid, 'checklist');
require_login($course, false, $cm, false, true);
require_sesskey();
observations::require_session($session, $cm);

$learnerdata = function () use ($session): array {
    return array_values(array_map(
        fn($l) => ['userid' => $l->userid, 'absent' => $l->absent, 'comment' => $l->comment],
        observations::learners((int) $session->id)
    ));
};
$out = fn(stdClass $cell): array => ['userid' => $cell->userid, 'itemid' => $cell->itemid, 'mark' => $cell->mark,
    'comment' => $cell->comment, 'checklist' => $cell->checklist];

try {
    $result = ['cells' => [], 'learners' => []];
    switch ($action) {
        case 'cell':
            // Tap to cycle: not marked, Yes, No, not marked.
            $current = observations::cell($session, $userid, $itemid)->mark;
            $next = [checklist_items::MARK_UNDECIDED => checklist_items::MARK_YES,
                checklist_items::MARK_YES => checklist_items::MARK_NO,
                checklist_items::MARK_NO => checklist_items::MARK_UNDECIDED][$current] ?? checklist_items::MARK_UNDECIDED;
            $result['cells'][] = $out(observations::set_mark($session, $userid, $itemid, $next));
            break;
        case 'set':
            $mark = required_param('mark', PARAM_INT);
            $result['cells'][] = $out(observations::set_mark($session, $userid, $itemid, $mark));
            break;
        case 'item':
            observations::toggle_item($session, $itemid);
            $result['cells'] = array_map($out, observations::cells($session));
            break;
        case 'learner':
            observations::toggle_learner($session, $userid);
            $result['cells'] = array_map($out, observations::cells($session));
            break;
        case 'absent':
            observations::set_absent($session, $userid, (bool) required_param('absent', PARAM_BOOL));
            $result['learners'] = $learnerdata();
            break;
        case 'comment':
            observations::set_comment($session, $userid, $itemid, required_param('text', PARAM_TEXT));
            $result['cells'][] = $out(observations::cell($session, $userid, $itemid));
            break;
        case 'overall':
            observations::set_overall($session, $userid, required_param('text', PARAM_TEXT));
            $result['learners'] = $learnerdata();
            break;
        default:
            throw new moodle_exception('invalidparameter', 'debug');
    }
} catch (moodle_exception $e) {
    $result = ['error' => $e->getMessage()];
}
echo json_encode($result);
