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
use report_evidencereporter\local\{access, sms_export};
use report_evidencereporter\reportbuilder\local\entities\{competency, unitresult};

/**
 * Unit results for SMS data source: one row per learner, unit and course, with the outcome code and dates a student
 * management system imports. Rename the columns in the report to match the SMS's import template.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class unitresults extends datasource {
    /**
     * Return user friendly name of the report source.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('datasourceunitresults', 'report_evidencereporter');
    }

    /**
     * Only offer this source when competencies are enabled on the site.
     *
     * @return bool
     */
    public static function is_available(): bool {
        return \core_competency\api::is_enabled();
    }

    /**
     * Initialise report.
     */
    protected function initialise(): void {
        $result = new unitresult();
        $ucc = $result->get_table_alias('competency_usercompcourse');
        $this->set_main_table('competency_usercompcourse', $ucc);
        $this->add_entity($result);

        // Units only: elements, criteria and evidence items have no result of their own in the SMS.
        $this->add_base_condition_sql("{$ucc}.competencyid " . sms_export::in_list(sms_export::get_unit_ids()));
        if ($access = access::get_sql("{$ucc}.userid", "{$ucc}.courseid")) {
            [$where, $params] = $access;
            $this->add_base_condition_sql($where, $params);
        }

        $competency = new competency();
        $c = $competency->get_table_alias('competency');
        $this->add_entity($competency
            ->add_join("JOIN {competency} {$c} ON {$c}.id = {$ucc}.competencyid")
            ->set_entity_title(new lang_string('entityunit', 'report_evidencereporter')));

        $user = new user();
        $u = $user->get_table_alias('user');
        $this->add_entity($user
            ->add_join("JOIN {user} {$u} ON {$u}.id = {$ucc}.userid")
            ->set_entity_title(terms::lang('entitylearner')));

        $course = new course();
        $co = $course->get_table_alias('course');
        $this->add_entity($course->add_join("JOIN {course} {$co} ON {$co}.id = {$ucc}.courseid"));

        $this->add_all_from_entities();
    }

    /**
     * Return the columns that will be added to the report upon creation.
     *
     * @return string[]
     */
    public function get_default_columns(): array {
        $columns = [
            'user:idnumber',
            'user:lastname',
            'user:firstname',
            'unitresult:qualificationcode',
            'competency:idnumber',
            'competency:name',
            'course:shortname',
        ];
        if (!sms_export::is_enabled()) {
            return array_merge($columns, ['unitresult:startdate', 'unitresult:enddate', 'unitresult:outcome',
                'unitresult:ratedby']);
        }
        if (sms_export::get_standard() === sms_export::STANDARD_VETIS) {
            // VET Information Standard: status, reason, assessment type and the date the learner entered that status.
            return array_merge($columns, ['unitresult:studentstatus', 'unitresult:statusreason',
                'unitresult:assessmenttype', 'unitresult:activitydate', 'unitresult:outcome', 'unitresult:ratedby']);
        }
        return array_merge($columns, ['unitresult:startdate', 'unitresult:enddate', 'unitresult:outcomecode',
            'unitresult:outcome', 'unitresult:ratedby']);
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
        ];
    }

    /**
     * Return the filters that will be added to the report upon creation.
     *
     * @return string[]
     */
    public function get_default_filters(): array {
        return [
            'course:fullname',
            'competency:framework',
            'unitresult:outcome',
            'unitresult:resultdate',
        ];
    }

    /**
     * Return the conditions that will be added to the report upon creation.
     *
     * @return string[]
     */
    public function get_default_conditions(): array {
        return [
            'competency:framework',
            'unitresult:outcome',
        ];
    }
}
