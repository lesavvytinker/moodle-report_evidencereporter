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
use core_reportbuilder\local\filters\{boolean_select, date, select};
use core_reportbuilder\local\report\{column, filter};
use lang_string;
use report_evidencereporter\local\sms_export;
use report_evidencereporter\reportbuilder\local\filters\quarter;
use stdClass;

/**
 * Unit result entity: a learner's result for one unit in one course, for export to a student management system.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class unitresult extends base {
    /** @var string[] Aggregation that makes no sense for these columns. */
    private const NO_AGGREGATION = ['avg', 'max', 'min', 'percent', 'sum'];

    /**
     * Database tables that this entity uses.
     *
     * @return string[]
     */
    protected function get_default_tables(): array {
        return ['competency_usercompcourse'];
    }

    /**
     * The default title for this entity.
     *
     * @return lang_string
     */
    protected function get_default_entity_title(): lang_string {
        return new lang_string('entityunitresult', 'report_evidencereporter');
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
     * A plain column of this entity.
     *
     * @param string $name
     * @param string $sql
     * @param int $type
     * @return column
     */
    private function column(string $name, string $sql, int $type = column::TYPE_TEXT): column {
        return (new column($name, new lang_string('unitresult_' . $name, 'report_evidencereporter'), $this->get_entity_name()))
            ->add_joins($this->get_joins())
            ->set_type($type)
            ->add_field($sql, $name)
            ->set_disabled_aggregation(self::NO_AGGREGATION);
    }

    /**
     * Returns list of all available columns.
     *
     * @return column[]
     */
    protected function get_all_columns(): array {
        $ucc = $this->get_table_alias('competency_usercompcourse');
        $outcome = sms_export::outcome_sql($ucc);
        $rated = sms_export::rated_time_sql($ucc);

        $columns[] = $this->column('outcome', $outcome)
            ->set_is_sortable(true)
            ->add_callback(static fn(?string $value): string => $value === null ? '' : sms_export::label($value));

        $columns[] = $this->column('qualificationcode', sms_export::qualification_code_sql("{$ucc}.competencyid"))
            ->set_is_sortable(true)
            ->add_callback(static fn(?string $value): string => $value === null ? '' : s($value));

        // Start date: the course's start date (the SMS usually holds the enrolment's own dates).
        $columns[] = $this->column(
            'startdate',
            "(SELECT sc.startdate FROM {course} sc WHERE sc.id = {$ucc}.courseid)",
            column::TYPE_TIMESTAMP
        )
            ->set_is_sortable(true)
            ->add_callback([sms_export::class, 'date']);

        // Result date: when the unit was last rated in the course; nothing until it is rated.
        $columns[] = $this->column('resultdate', $rated, column::TYPE_TIMESTAMP)
            ->set_is_sortable(true)
            ->add_callback([sms_export::class, 'date']);

        // End date: the result date once rated, else the course's end date.
        $courseend = "(SELECT ec.enddate FROM {course} ec WHERE ec.id = {$ucc}.courseid)";
        $columns[] = $this->column('enddate', "COALESCE({$rated}, {$courseend})", column::TYPE_TIMESTAMP)
            ->set_is_sortable(true)
            ->add_callback([sms_export::class, 'date']);

        $columns[] = $this->column('ratedby', sms_export::rated_by_sql($ucc), column::TYPE_INTEGER)
            ->set_is_sortable(false)
            ->set_disabled_aggregation_all()
            ->add_callback(static function ($userid): string {
                static $names = [];
                if (empty($userid)) {
                    return '';
                }
                if (!array_key_exists((int) $userid, $names)) {
                    $user = \core_user::get_user((int) $userid);
                    $names[(int) $userid] = $user ? fullname($user) : '';
                }
                return s($names[(int) $userid]);
            });

        // Columns for an Australian student management system: only with the Australian VET profile.
        if (!sms_export::is_enabled()) {
            return $columns;
        }
        $isrpl = "CASE WHEN {$ucc}.courseid " . sms_export::in_list(sms_export::get_rpl_course_ids()) . " THEN 1 ELSE 0 END";
        $state = function (column $column) use ($ucc, $outcome, $rated, $isrpl): column {
            return $column
                ->add_field(sms_export::commenced_sql($ucc), 'commenced')
                ->add_field($isrpl, 'isrpl')
                ->add_field($rated, 'rated')
                ->add_field(sms_export::enrolment_time_sql($ucc, 'start'), 'enrolstart')
                ->add_field(sms_export::enrolment_time_sql($ucc, 'created'), 'enrolcreated')
                ->add_field(sms_export::enrolment_time_sql($ucc, 'suspended'), 'suspended');
        };

        // Outcome code under the reporting standard (AVETMISS before the transition date, if there is one).
        $columns[] = $state($this->column('outcomecode', $outcome))
            ->set_is_sortable(false)
            ->set_disabled_aggregation_all()
            ->add_callback(static function (?string $value, \stdClass $row): string {
                if ($value === null) {
                    return '';
                }
                $standard = sms_export::standard_for((int) $row->rated);
                return s(sms_export::code($value, $standard, !empty($row->commenced)));
            });

        $columns[] = $this->column('isrpl', $isrpl, column::TYPE_BOOLEAN)
            ->set_is_sortable(true)
            ->add_callback(static fn($value): string => $value === null ? '' : get_string($value ? 'yes' : 'no'));

        // VET Information Standard: student status, status reason, subject assessment type and student activity date.
        $columns[] = $state($this->column('studentstatus', $outcome))
            ->set_is_sortable(false)
            ->set_disabled_aggregation_all()
            ->add_callback(static fn(?string $value, \stdClass $row): string =>
                $value === null ? '' : sms_export::vetis_status($value, !empty($row->commenced)));

        $columns[] = $state($this->column('statusreason', $outcome))
            ->set_is_sortable(false)
            ->set_disabled_aggregation_all()
            ->add_callback(static fn(?string $value, \stdClass $row): string =>
                $value === null ? '' : sms_export::vetis_reason($value, !empty($row->commenced)));

        $columns[] = $state($this->column('assessmenttype', $outcome))
            ->set_is_sortable(false)
            ->set_disabled_aggregation_all()
            ->add_callback(static fn(?string $value, \stdClass $row): string =>
                $value === null ? '' : sms_export::vetis_assessment_type(!empty($row->isrpl), $value));

        $columns[] = $state($this->column('activitydate', $outcome))
            ->set_is_sortable(false)
            ->set_disabled_aggregation_all()
            ->add_callback(static function (?string $value, \stdClass $row): string {
                if ($value === null) {
                    return '';
                }
                $row->outcome = $value;
                return sms_export::date(sms_export::activity_time($row));
            });

        return $columns;
    }

    /**
     * Return list of all available filters.
     *
     * @return filter[]
     */
    protected function get_all_filters(): array {
        $ucc = $this->get_table_alias('competency_usercompcourse');

        $filters[] = (new filter(
            select::class,
            'outcome',
            new lang_string('unitresult_outcome', 'report_evidencereporter'),
            $this->get_entity_name(),
            sms_export::outcome_sql($ucc)
        ))
            ->add_joins($this->get_joins())
            ->set_options_callback([sms_export::class, 'get_outcome_options']);

        $filters[] = (new filter(
            date::class,
            'resultdate',
            new lang_string('unitresult_resultdate', 'report_evidencereporter'),
            $this->get_entity_name(),
            sms_export::rated_time_sql($ucc)
        ))
            ->add_joins($this->get_joins());

        $filters[] = (new filter(
            quarter::class,
            'resultquarter',
            new lang_string('unitresult_resultquarter', 'report_evidencereporter'),
            $this->get_entity_name(),
            sms_export::rated_time_sql($ucc)
        ))
            ->add_joins($this->get_joins());

        if (sms_export::is_enabled()) {
            $filters[] = (new filter(
                boolean_select::class,
                'isrpl',
                new lang_string('unitresult_isrpl', 'report_evidencereporter'),
                $this->get_entity_name(),
                "CASE WHEN {$ucc}.courseid " . sms_export::in_list(sms_export::get_rpl_course_ids()) . " THEN 1 ELSE 0 END"
            ))
                ->add_joins($this->get_joins());
        }

        return $filters;
    }
}
