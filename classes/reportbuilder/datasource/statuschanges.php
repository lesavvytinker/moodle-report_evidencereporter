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

namespace report_evidencereporter\reportbuilder\datasource;

use core_reportbuilder\datasource;
use core_reportbuilder\local\entities\{course, user};
use lang_string;
use report_evidencereporter\local\terms;
use report_evidencereporter\local\{access, sms_export, status_log};
use report_evidencereporter\reportbuilder\local\entities\{competency, statuschange};

/**
 * Unit status changes data source: one row per change in a learner's status for a unit in a course, with its status,
 * reason and activity date, as the VET Information Standard reports them. Filter on the quarter a change was recorded
 * in to send each change exactly once.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class statuschanges extends datasource {
    /**
     * Return user friendly name of the report source.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('datasourcestatuschanges', 'report_evidencereporter');
    }

    /**
     * Only with competencies on and the Australian VET profile in use.
     *
     * @return bool
     */
    public static function is_available(): bool {
        return \core_competency\api::is_enabled() && sms_export::is_enabled();
    }

    /**
     * Initialise report.
     */
    protected function initialise(): void {
        $change = new statuschange();
        $s = $change->get_table_alias(status_log::TABLE);
        $this->set_main_table(status_log::TABLE, $s);
        $this->add_entity($change);
        if ($access = access::get_sql("{$s}.userid", "{$s}.courseid")) {
            [$where, $params] = $access;
            $this->add_base_condition_sql($where, $params);
        }

        $competency = new competency();
        $c = $competency->get_table_alias('competency');
        $this->add_entity($competency
            ->add_join("JOIN {competency} {$c} ON {$c}.id = {$s}.competencyid")
            ->set_entity_title(new lang_string('entityunit', 'report_evidencereporter')));

        $user = new user();
        $u = $user->get_table_alias('user');
        $this->add_entity($user
            ->add_join("JOIN {user} {$u} ON {$u}.id = {$s}.userid")
            ->set_entity_title(terms::lang('entitylearner')));

        $course = new course();
        $co = $course->get_table_alias('course');
        $this->add_entity($course->add_join("JOIN {course} {$co} ON {$co}.id = {$s}.courseid"));

        $this->add_all_from_entities();
    }

    /**
     * Return the columns that will be added to the report upon creation.
     *
     * @return string[]
     */
    public function get_default_columns(): array {
        return [
            'user:idnumber',
            'user:lastname',
            'user:firstname',
            'statuschange:qualificationcode',
            'competency:idnumber',
            'course:shortname',
            'statuschange:studentstatus',
            'statuschange:statusreason',
            'statuschange:assessmenttype',
            'statuschange:activitydate',
            'statuschange:recorded',
        ];
    }

    /**
     * Return the default sorting that will be added to the report once it is created.
     *
     * @return int[]
     */
    public function get_default_column_sorting(): array {
        return [
            'user:lastname' => SORT_ASC,
            'competency:idnumber' => SORT_ASC,
            'statuschange:activitydate' => SORT_ASC,
        ];
    }

    /**
     * Return the filters that will be added to the report upon creation.
     *
     * @return string[]
     */
    public function get_default_filters(): array {
        return [
            'statuschange:recordedquarter',
            'statuschange:activityquarter',
            'statuschange:studentstatus',
            'course:fullname',
        ];
    }

    /**
     * Return the conditions that will be added to the report upon creation.
     *
     * @return string[]
     */
    public function get_default_conditions(): array {
        return [
            'statuschange:recordedquarter',
            'competency:framework',
        ];
    }
}
