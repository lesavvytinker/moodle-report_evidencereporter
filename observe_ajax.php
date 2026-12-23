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

use report_evidencereporter\local\observations;

$sessionid = required_param('session', PARAM_INT);
$action = required_param('action', PARAM_ALPHA);
$userid = optional_param('userid', 0, PARAM_INT);
$itemid = optional_param('itemid', 0, PARAM_INT);

$session = observations::get_session($sessionid);
[$course, $cm] = get_course_and_cm_from_cmid($session->cmid, 'checklist');
require_login($course, false, $cm, false, true);
\report_evidencereporter\local\terms::use_course((int) $course->id);
require_sesskey();
observations::require_session($session, $cm);

try {
    $result = observations::apply_action(
        $session,
        $action,
        $userid,
        $itemid,
        $action === 'absent' ? (int) required_param('absent', PARAM_BOOL) : optional_param('mark', 0, PARAM_INT),
        in_array($action, ['comment', 'overall']) ? required_param('text', PARAM_TEXT) : ''
    );
} catch (moodle_exception $e) {
    $result = ['error' => $e->getMessage()];
}
echo json_encode($result);
