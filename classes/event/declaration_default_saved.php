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

namespace report_evidencereporter\event;

/**
 * A default RA and LLN answer was set, changed or removed for a course or category (for everyone, or one learner).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class declaration_default_saved extends \core\event\base {
    /**
     * Init.
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'report_evidencereporter_ddef';
    }

    /**
     * Name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventdeclarationdefaultsaved', 'report_evidencereporter');
    }

    /**
     * Description.
     *
     * @return string
     */
    public function get_description() {
        $answer = fn($value) => $value === null ? 'not set' : (empty($value) ? 'no' : 'yes');
        $ra = $answer($this->other['ra'] ?? null);
        $lln = $answer($this->other['lln'] ?? null);
        $who = $this->relateduserid ? "the user with id '{$this->relateduserid}'" : 'everyone';
        return "The user with id '{$this->userid}' set the default reasonable adjustment to '{$ra}' and LLN to '{$lln}' " .
            "for {$who} in the context with id '{$this->contextid}'.";
    }

    /**
     * URL.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/report/evidencereporter/defaults.php', ['contextid' => $this->contextid]);
    }

    /**
     * Object id mapping for restore.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'report_evidencereporter_ddef', 'restore' => \core\event\base::NOT_MAPPED];
    }
}
