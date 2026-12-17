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

namespace report_evidencereporter\task;

/**
 * Scheduled task: set competency links made since the last run to Do nothing, by the "New competency rules" setting.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class new_rules extends \core\task\scheduled_task {
    /**
     * Name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('tasknewrules', 'report_evidencereporter');
    }

    /**
     * Run it.
     */
    public function execute() {
        if (!\core_competency\api::is_enabled()) {
            return;
        }
        $changed = \report_evidencereporter\local\rule_outcomes::apply_new();
        if ($changed->course || $changed->activity) {
            mtrace('Evidence Reporter: set ' . $changed->course . ' course and ' . $changed->activity
                . ' activity competency links to Do nothing.');
        }
    }
}
