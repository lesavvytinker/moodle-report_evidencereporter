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
 * Web service: start an observation session on a checklist, for a group (or everyone the user can see) or one learner.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observe_start extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The checklist activity'),
            'groupid' => new external_value(PARAM_INT, 'The group (0: everyone the user can see)', VALUE_DEFAULT, 0),
            'userid' => new external_value(PARAM_INT, 'One learner (0: a group session)', VALUE_DEFAULT, 0),
            'observedate' => new external_value(PARAM_TEXT, 'The date observed, YYYY-MM-DD (empty: today)', VALUE_DEFAULT, ''),
            'setting' => new external_value(PARAM_TEXT, 'Where it took place', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Start it.
     *
     * @param int $cmid
     * @param int $groupid
     * @param int $userid
     * @param string $observedate
     * @param string $setting
     * @return array
     */
    public static function execute(
        int $cmid,
        int $groupid = 0,
        int $userid = 0,
        string $observedate = '',
        string $setting = ''
    ): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid, 'groupid' => $groupid,
            'userid' => $userid, 'observedate' => $observedate, 'setting' => $setting]);
        [, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'checklist');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        observations::require_observe($cm);
        $groupid = $params['userid'] ? 0 : $params['groupid'];
        if (!in_array($groupid, array_keys(observations::group_options($cm)))) {
            throw new \moodle_exception('nopermissions', 'error', '', 'group');
        }
        $date = 0;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $params['observedate'], $m)) {
            $date = make_timestamp((int) $m[1], (int) $m[2], (int) $m[3], 12);
        }
        $id = observations::create_session(
            $cm,
            $groupid,
            $params['userid'],
            $date ?: time(),
            $params['setting'],
            (int) $USER->id
        );
        return ['sessionid' => $id];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'sessionid' => new external_value(PARAM_INT, 'The new session'),
        ]);
    }
}
