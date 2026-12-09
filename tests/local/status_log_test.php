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

namespace report_evidencereporter\local;

#[\PHPUnit\Framework\Attributes\CoversClass(status_log::class)]
/**
 * Tests for the status change log.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\status_log
 * @covers     \report_evidencereporter\observer
 */
final class status_log_test extends \advanced_testcase {
    /**
     * Reset caches.
     */
    protected function setUp(): void {
        global $SESSION;
        parent::setUp();
        $this->resetAfterTest();
        set_config('releasehold', 0, 'report_evidencereporter');
        sms_export::reset_cache();
        status_log::reset_cache();
        unset($SESSION->report_evidencereporter_visited);
    }

    /**
     * A framework (qualification > unit > element > criterion) and a course delivering the unit.
     *
     * @return array [course, unit competency ID]
     */
    private function setup_course(): array {
        $gen = $this->getDataGenerator();
        /** @var \core_competency_generator $cgen */
        $cgen = $gen->get_plugin_generator('core_competency');
        $scale = $gen->create_scale(['scale' => 'Not yet competent,Competent']);
        $config = json_encode([['scaleid' => $scale->id], ['id' => 2, 'scaledefault' => 1, 'proficient' => 1]]);
        $framework = $cgen->create_framework(['scaleid' => $scale->id, 'scaleconfiguration' => $config]);
        $fid = $framework->get('id');
        $qual = $cgen->create_competency(['competencyframeworkid' => $fid, 'idnumber' => 'CHC52025']);
        $unit = $cgen->create_competency(['competencyframeworkid' => $fid, 'parentid' => $qual->get('id'), 'idnumber' => 'U1']);
        $element = $cgen->create_competency(['competencyframeworkid' => $fid, 'parentid' => $unit->get('id')]);
        $cgen->create_competency(['competencyframeworkid' => $fid, 'parentid' => $element->get('id')]);
        $course = $gen->create_course(['shortname' => 'U1 T1 2027']);
        $cgen->create_course_competency(['courseid' => $course->id, 'competencyid' => $unit->get('id')]);
        sms_export::reset_cache();
        status_log::reset_cache();
        return [$course, (int) $unit->get('id')];
    }

    /**
     * The changes logged for a learner, oldest first, as "status/reason".
     *
     * @param int $userid
     * @return string[]
     */
    private function changes(int $userid): array {
        global $DB;
        return array_values(array_map(
            fn($r) => $r->status . '/' . $r->reason,
            $DB->get_records(status_log::TABLE, ['userid' => $userid], 'id')
        ));
    }

    /**
     * Enrolling, going into the course, two ratings, then suspension: each change logged once.
     */
    public function test_events(): void {
        global $DB, $SESSION;
        [$course, $unitid] = $this->setup_course();
        $gen = $this->getDataGenerator();
        $finn = $gen->create_user();
        $gen->enrol_user($finn->id, $course->id, 'student');
        $this->assertSame(['registered/notapplicable'], $this->changes((int) $finn->id));

        // Going into the course twice commences once.
        $this->setUser($finn);
        foreach ([1, 2] as $visit) {
            \core\event\course_viewed::create(['context' => \context_course::instance($course->id)])->trigger();
            unset($SESSION->report_evidencereporter_visited);
        }
        $this->assertSame(['registered/notapplicable', 'commenced/notapplicable'], $this->changes((int) $finn->id));

        // Rated not yet competent, then competent: two conclusions.
        $this->setAdminUser();
        \core_competency\api::grade_competency_in_course($course, $finn->id, $unitid, 1);
        $this->waitForSecond();
        \core_competency\api::grade_competency_in_course($course, $finn->id, $unitid, 2);
        $this->assertSame(['registered/notapplicable', 'commenced/notapplicable', 'concluded/unsuccessful',
            'concluded/successful'], $this->changes((int) $finn->id));

        // Suspending after the unit is concluded changes nothing.
        $manual = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual']);
        $manual->update_user_enrol($instance, $finn->id, ENROL_USER_SUSPENDED);
        $this->assertCount(4, $this->changes((int) $finn->id));

        // Withdrawn before going in: cancelled. After going in: formal withdrawal.
        $pia = $gen->create_user();
        $will = $gen->create_user();
        $gen->enrol_user($pia->id, $course->id, 'student');
        $gen->enrol_user($will->id, $course->id, 'student');
        $this->setUser($will);
        \core\event\course_viewed::create(['context' => \context_course::instance($course->id)])->trigger();
        $this->setAdminUser();
        $manual->update_user_enrol($instance, $pia->id, ENROL_USER_SUSPENDED);
        $manual->update_user_enrol($instance, $will->id, ENROL_USER_SUSPENDED);
        $this->assertSame(['registered/notapplicable', 'cancelled/notapplicable'], $this->changes((int) $pia->id));
        $this->assertSame(
            ['registered/notapplicable', 'commenced/notapplicable', 'concluded/formalwithdrawal'],
            $this->changes((int) $will->id)
        );
    }

    /**
     * The backfill rebuilds the log from Moodle's history, and running it again adds nothing.
     */
    public function test_backfill(): void {
        global $DB;
        [$course, $unitid] = $this->setup_course();
        $gen = $this->getDataGenerator();
        $finn = $gen->create_user();
        $pia = $gen->create_user();
        $gen->enrol_user($finn->id, $course->id, 'student');
        $gen->enrol_user($pia->id, $course->id, 'student');
        $DB->insert_record('user_lastaccess', (object) ['userid' => $finn->id, 'courseid' => $course->id,
            'timeaccess' => time()]);
        $this->setAdminUser();
        \core_competency\api::grade_competency_in_course($course, $finn->id, $unitid, 2);
        $DB->set_field_select('user_enrolments', 'status', ENROL_USER_SUSPENDED, 'userid = ?', [$pia->id]);
        $DB->delete_records(status_log::TABLE);

        $this->assertSame(5, status_log::backfill());
        $this->assertSame(
            ['registered/notapplicable', 'commenced/notapplicable', 'concluded/successful'],
            $this->changes((int) $finn->id)
        );
        $this->assertSame(['registered/notapplicable', 'cancelled/notapplicable'], $this->changes((int) $pia->id));
        $this->assertSame(0, status_log::backfill());
    }

    /**
     * Not kept without the Australian VET profile.
     */
    public function test_not_vet(): void {
        global $DB;
        [$course] = $this->setup_course();
        set_config('profile', 'highered', 'report_evidencereporter');
        $this->getDataGenerator()->enrol_user($this->getDataGenerator()->create_user()->id, $course->id, 'student');
        $this->assertSame(0, $DB->count_records(status_log::TABLE));
    }

    /**
     * Calendar quarters, and the one before.
     */
    public function test_quarter_bounds(): void {
        $this->setTimezone('Australia/Brisbane');
        $feb = make_timestamp(2027, 2, 15, 12, 0, 0);
        $this->assertSame([make_timestamp(2027, 1, 1), make_timestamp(2027, 4, 1)], status_log::quarter_bounds($feb));
        $this->assertSame([make_timestamp(2026, 10, 1), make_timestamp(2027, 1, 1)], status_log::quarter_bounds($feb, -1));
        $nov = make_timestamp(2026, 11, 3, 12, 0, 0);
        $this->assertSame([make_timestamp(2026, 10, 1), make_timestamp(2027, 1, 1)], status_log::quarter_bounds($nov));
        $this->assertSame([make_timestamp(2027, 1, 1), make_timestamp(2027, 4, 1)], status_log::quarter_bounds($nov, 1));
        $this->assertSame('Q1 2027 (Jan–Mar)', status_log::quarter_name(make_timestamp(2027, 1, 1)));
    }
}
