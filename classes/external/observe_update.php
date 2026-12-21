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

namespace report_evidencereporter\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use report_evidencereporter\local\observations;

/**
 * Web service: one tap in an observation session (the Moodle app, and anything else that marks by observation).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observe_update extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionid' => new external_value(PARAM_INT, 'The observation session'),
            'action' => new external_value(PARAM_ALPHA, 'cell, set, item, learner, absent, comment, overall, finish or reopen'),
            'userid' => new external_value(PARAM_INT, 'The learner', VALUE_DEFAULT, 0),
            'itemid' => new external_value(PARAM_INT, 'The checklist item', VALUE_DEFAULT, 0),
            'mark' => new external_value(
                PARAM_INT,
                'For set: 0 not marked, 1 yes, 2 no; for absent and finish: 1 or 0',
                VALUE_DEFAULT,
                0
            ),
            'text' => new external_value(PARAM_TEXT, 'For comment and overall', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Do it.
     *
     * @param int $sessionid
     * @param string $action
     * @param int $userid
     * @param int $itemid
     * @param int $mark
     * @param string $text
     * @return array
     */
    public static function execute(
        int $sessionid,
        string $action,
        int $userid = 0,
        int $itemid = 0,
        int $mark = 0,
        string $text = ''
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), ['sessionid' => $sessionid, 'action' => $action,
            'userid' => $userid, 'itemid' => $itemid, 'mark' => $mark, 'text' => $text]);
        $session = observations::get_session($params['sessionid']);
        [, $cm] = get_course_and_cm_from_cmid($session->cmid, 'checklist');
        self::validate_context(\context_module::instance($cm->id));
        observations::require_session($session, $cm);
        $result = observations::apply_action(
            $session,
            $params['action'],
            $params['userid'],
            $params['itemid'],
            $params['mark'],
            $params['text']
        );
        return ['status' => true, 'result' => json_encode($result)];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_BOOL, 'Saved'),
            'result' => new external_value(PARAM_RAW, 'JSON: the cells and learners that changed'),
        ]);
    }
}
