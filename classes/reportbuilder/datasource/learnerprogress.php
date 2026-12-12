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
use core_course\reportbuilder\local\entities\course_category;
use core_reportbuilder\local\entities\{course, user};
use lang_string;
use report_evidencereporter\local\{access, progress as progress_sql};
use report_evidencereporter\reportbuilder\local\entities\progress;

/**
 * Learner progress data source: one row per learner and course, with units achieved against time elapsed and a status
 * that flags who needs following up (Overdue, Not started, Inactive, Behind). Schedule it to email support staff.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class learnerprogress extends datasource {
    /**
     * Return user friendly name of the report source.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('datasourcelearnerprogress', 'report_evidencereporter');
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
        $progress = new progress();
        $ue = $progress->get_table_alias('user_enrolments');
        $e = $progress->get_table_alias('enrol');
        $this->set_main_table('user_enrolments', $ue);
        $this->add_join("JOIN {enrol} {$e} ON {$e}.id = {$ue}.enrolid");
        $this->add_entity($progress);
        $this->add_base_condition_sql(progress_sql::where_sql($ue, $e));
        if ($access = access::get_sql("{$ue}.userid", "{$e}.courseid")) {
            [$where, $params] = $access;
            $this->add_base_condition_sql($where, $params);
        }

        $user = new user();
        $u = $user->get_table_alias('user');
        $this->add_entity($user
            ->add_join("JOIN {user} {$u} ON {$u}.id = {$ue}.userid AND {$u}.deleted = 0")
            ->set_entity_title(new lang_string('entitylearner', 'report_evidencereporter')));

        $course = new course();
        $co = $course->get_table_alias('course');
        $this->add_entity($course->add_join("JOIN {course} {$co} ON {$co}.id = {$e}.courseid"));

        $category = new course_category();
        $cat = $category->get_table_alias('course_categories');
        $this->add_entity($category
            ->add_joins($course->get_joins())
            ->add_join("JOIN {course_categories} {$cat} ON {$cat}.id = {$co}.category"));

        $this->add_all_from_entities();
    }

    /**
     * Return the columns that will be added to the report upon creation.
     *
     * @return string[]
     */
    public function get_default_columns(): array {
        return [
            'user:fullnamewithlink',
            'course:coursefullnamewithlink',
            'progress:status',
            'progress:achieved',
            'progress:total',
            'progress:percent',
            'progress:expected',
            'progress:lastactive',
            'progress:end',
        ];
    }

    /**
     * Return the default sorting that will be added to the report once it is created.
     *
     * @return int[]
     */
    public function get_default_column_sorting(): array {
        return [
            'progress:percent' => SORT_ASC,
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
            'progress:status',
            'progress:percent',
        ];
    }

    /**
     * Return the conditions that will be added to the report upon creation.
     *
     * @return string[]
     */
    public function get_default_conditions(): array {
        return [
            'course_category:name',
            'progress:status',
        ];
    }
}
