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

declare(strict_types=1);

namespace report_evidencereporter\reportbuilder\local\filters;

use core_reportbuilder\local\filters\base;
use core_reportbuilder\local\helpers\database;
use MoodleQuickForm;
use report_evidencereporter\local\status_log;

/**
 * Quarter filter: a date in the previous quarter, the current quarter, or a chosen one (calendar quarters, in the
 * user's time zone). Set as a condition to Previous quarter, a scheduled report sends that quarter every time.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quarter extends base {
    /** @var int Any date. */
    public const ANY = 0;
    /** @var int The quarter before this one. */
    public const PREVIOUS = 1;
    /** @var int This quarter. */
    public const CURRENT = 2;
    /** @var int A chosen quarter. */
    public const CHOSEN = 3;

    /** @var int Quarters offered to choose from (this one and those before). */
    private const CHOICES = 12;

    /**
     * The operators.
     *
     * @return string[]
     */
    private function get_operators(): array {
        return [
            self::ANY => get_string('filterisanyvalue', 'core_reportbuilder'),
            self::PREVIOUS => get_string('quarterprevious', 'report_evidencereporter'),
            self::CURRENT => get_string('quartercurrent', 'report_evidencereporter'),
            self::CHOSEN => get_string('quarterchosen', 'report_evidencereporter'),
        ];
    }

    /**
     * Quarters to choose from: this one and the eleven before, by their start time.
     *
     * @return string[] start => name
     */
    public static function get_quarter_choices(): array {
        $choices = [];
        for ($offset = 0; $offset > -self::CHOICES; $offset--) {
            [$start] = status_log::quarter_bounds(time(), $offset);
            $choices[$start] = status_log::quarter_name($start);
        }
        return $choices;
    }

    /**
     * The filter's form elements.
     *
     * @param MoodleQuickForm $mform
     */
    public function setup_form(MoodleQuickForm $mform): void {
        $header = $this->get_header();
        $elements = [
            $mform->createElement(
                'select',
                "{$this->name}_operator",
                get_string('filterfieldoperator', 'core_reportbuilder', $header),
                $this->get_operators()
            ),
            $mform->createElement(
                'select',
                "{$this->name}_value",
                get_string('filterfieldvalue', 'core_reportbuilder', $header),
                self::get_quarter_choices()
            ),
        ];
        $mform->addGroup($elements, "{$this->name}_group", $header, '', false)->setHiddenLabel(true);
        $mform->hideIf("{$this->name}_value", "{$this->name}_operator", 'neq', self::CHOSEN);
    }

    /**
     * The quarter's bounds for the filter's values, or null for any date.
     *
     * @param array $values
     * @return int[]|null
     */
    public function get_bounds(array $values): ?array {
        $operator = (int) ($values["{$this->name}_operator"] ?? self::ANY);
        switch ($operator) {
            case self::PREVIOUS:
                return status_log::quarter_bounds(time(), -1);
            case self::CURRENT:
                return status_log::quarter_bounds(time());
            case self::CHOSEN:
                $start = (int) ($values["{$this->name}_value"] ?? 0);
                return $start ? status_log::quarter_bounds($start) : null;
        }
        return null;
    }

    /**
     * SQL for the filter.
     *
     * @param array $values
     * @return array [sql, params]
     */
    public function get_sql_filter(array $values): array {
        $bounds = $this->get_bounds($values);
        if ($bounds === null) {
            return ['', []];
        }
        $field = $this->filter->get_field_sql();
        $params = $this->filter->get_field_params();
        $from = database::generate_param_name();
        $to = database::generate_param_name();
        return ["({$field} >= :{$from} AND {$field} < :{$to})", $params + [$from => $bounds[0], $to => $bounds[1]]];
    }

    /**
     * Sample values, for the stress tests.
     *
     * @return array
     */
    public function get_sample_values(): array {
        return ["{$this->name}_operator" => self::PREVIOUS];
    }
}
