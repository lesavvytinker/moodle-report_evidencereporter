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

namespace report_evidencereporter\reportbuilder\local\entities;

use core_reportbuilder\local\entities\base;
use core_reportbuilder\local\filters\{number, select};
use core_reportbuilder\local\report\{column, filter};
use lang_string;
use report_evidencereporter\local\progress as progress_sql;

/**
 * Learner progress entity: a learner's progress through the units of a course they're enrolled in.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class progress extends base {
    /**
     * Database tables that this entity uses.
     *
     * @return string[]
     */
    protected function get_default_tables(): array {
        return ['user_enrolments', 'enrol'];
    }

    /**
     * The default title for this entity.
     *
     * @return lang_string
     */
    protected function get_default_entity_title(): lang_string {
        return new lang_string('entityprogress', 'report_evidencereporter');
    }

    /**
     * Initialise the entity.
     *
     * @return base
     */
    public function initialise(): base {
        foreach ($this->get_all_columns() as $column) {
            $this->add_column($column);
        }
        foreach ($this->get_all_filters() as $filter) {
            $this->add_filter($filter)->add_condition($filter);
        }
        return $this;
    }

    /**
     * The SQL pieces.
     *
     * @return string[]
     */
    private function sql(): array {
        return progress_sql::sql($this->get_table_alias('user_enrolments'), $this->get_table_alias('enrol'));
    }

    /**
     * A column of this entity.
     *
     * @param string $name
     * @param string $sql
     * @param int $type
     * @return column
     */
    private function column(string $name, string $sql, int $type): column {
        return (new column($name, new lang_string('progresscol_' . $name, 'report_evidencereporter'), $this->get_entity_name()))
            ->add_joins($this->get_joins())
            ->set_type($type)
            ->add_field($sql, $name)
            ->set_is_sortable(true);
    }

    /**
     * Returns list of all available columns.
     *
     * @return column[]
     */
    protected function get_all_columns(): array {
        $sql = $this->sql();
        $columns[] = $this->column('status', $sql['status'], column::TYPE_TEXT)
            ->set_disabled_aggregation_all()
            ->add_callback(static fn(?string $value): string => $value === null ? ''
                : get_string('progress_' . $value, 'report_evidencereporter'));
        $columns[] = $this->column('achieved', $sql['achieved'], column::TYPE_INTEGER);
        $columns[] = $this->column('total', $sql['total'], column::TYPE_INTEGER);
        $columns[] = $this->column('percent', $sql['percent'], column::TYPE_INTEGER)
            ->add_callback(static fn($value): string => $value === null ? '' : (int) $value . '%');
        $columns[] = $this->column('expected', $sql['expected'], column::TYPE_INTEGER)
            ->add_callback(static fn($value): string => $value === null ? '' : (int) $value . '%');
        foreach (['lastevidence', 'lastaccess', 'lastactive', 'start', 'end'] as $name) {
            $columns[] = $this->column($name, $sql[$name], column::TYPE_TIMESTAMP)
                ->add_callback(static fn($value): string => empty($value) ? '' : userdate(
                    (int) $value,
                    get_string('strftimedatefullshort', 'langconfig')
                ));
        }
        $now = progress_sql::now();
        $columns[] = $this->column('daysinactive', "CASE WHEN COALESCE({$sql['lastactive']}, 0) = 0 THEN NULL
            ELSE ({$now} - {$sql['lastactive']}) / " . DAYSECS . " END", column::TYPE_INTEGER);
        return $columns;
    }

    /**
     * Return list of all available filters.
     *
     * @return filter[]
     */
    protected function get_all_filters(): array {
        $sql = $this->sql();
        $filters[] = (new filter(
            select::class,
            'status',
            new lang_string('progresscol_status', 'report_evidencereporter'),
            $this->get_entity_name(),
            $sql['status']
        ))
            ->add_joins($this->get_joins())
            ->set_options_callback([progress_sql::class, 'get_status_options']);
        $filters[] = (new filter(
            number::class,
            'percent',
            new lang_string('progresscol_percent', 'report_evidencereporter'),
            $this->get_entity_name(),
            $sql['percent']
        ))
            ->add_joins($this->get_joins());
        return $filters;
    }
}
