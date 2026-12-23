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

use report_evidencereporter\hook_callbacks;

#[\PHPUnit\Framework\Attributes\CoversClass(terms::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(hook_callbacks::class)]
/**
 * Tests for the wording of each terminology profile, and for the links learners get in the course menu.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\terms
 * @covers     \report_evidencereporter\hook_callbacks
 */
final class terms_test extends \advanced_testcase {
    /**
     * A course that delivers one unit of a framework, with a learner and a teacher.
     *
     * @return \stdClass
     */
    private function setup_data(): \stdClass {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $lpg = $gen->get_plugin_generator('core_competency');
        $framework = $lpg->create_framework();
        $unit = $lpg->create_competency(['competencyframeworkid' => $framework->get('id'), 'idnumber' => 'PSY101']);
        $course = $gen->create_course();
        \core_competency\api::add_competency_to_course($course->id, $unit->get('id'));
        return (object) ['framework' => $framework, 'course' => $course,
            'learner' => $gen->create_and_enrol($course, 'student'),
            'teacher' => $gen->create_and_enrol($course, 'teacher')];
    }

    /**
     * The higher education profile has its own wording; strings without one, and other profiles, use the plugin's.
     */
    public function test_str(): void {
        $this->resetAfterTest();
        set_config('profile', terms::AU_VET, 'report_evidencereporter');
        $this->assertSame('Validation log', terms::str('validationlog'));
        $this->assertSame('From outside the RTO', terms::str('validatorindependent'));
        set_config('profile', terms::HIGHER_ED, 'report_evidencereporter');
        $this->assertSame('Moderation log', terms::str('validationlog'));
        $this->assertSame('Moderation log', (string) terms::lang('validationlog'));
        $this->assertSame('From outside your organisation', terms::str('validatorindependent'));
        $this->assertSame('Sign off 3 unit(s) as Achieved', terms::str('signoffconfirm', '3 unit(s)'));
        $this->assertSame(get_string('signoffunits', 'report_evidencereporter'), terms::str('signoffunits'));
        $this->assertSame('validatorcredentials_highered', terms::help('validatorcredentials'));
        $this->assertSame(['obslearners' => 'Students'], terms::labels(['obslearners']));
        set_config('profile', terms::GENERIC, 'report_evidencereporter');
        $this->assertSame('Validation log', terms::str('validationlog'));
        $this->assertContains('Moderator findings', terms::every_wording('samplefindings'));
        $this->assertContains('Validator findings', terms::every_wording('samplefindings'));
    }

    /**
     * No vocational words are left in the higher education wording, and every version has the placeholders of the string
     * it stands in for.
     */
    public function test_higher_education_strings(): void {
        $strings = get_string_manager()->load_component_strings('report_evidencereporter', 'en');
        $count = 0;
        foreach ($strings as $key => $text) {
            if (!str_contains($key, '_highered') || str_starts_with($key, 'term_') || str_starts_with($key, 'profile_')) {
                continue;
            }
            $base = str_replace('_highered', '', $key);
            $this->assertArrayHasKey($base, $strings, $key);
            $words = preg_replace('/\{[^}]*\}|<[^>]*>/', '', $text);
            $this->assertDoesNotMatchRegularExpression(
                '/\b(RTOs?|learners?|assessors?|validat(e|ed|ion|ions|or|ors)|competent|AVETMISS|ASQA|Outcome Standard)\b/i',
                $words,
                $key
            );
            preg_match_all('/\{[^}]*\}/', $strings[$base], $before);
            preg_match_all('/\{[^}]*\}/', $text, $after);
            $this->assertSame([], array_diff($after[0], $before[0]), $key);
            $count++;
        }
        $this->assertGreaterThan(300, $count);
    }

    /**
     * A course uses the profile of its frameworks.
     */
    public function test_for_course(): void {
        $d = $this->setup_data();
        $courseid = (int) $d->course->id;
        $this->assertSame(terms::AU_VET, terms::for_course($courseid));
        set_config(
            'frameworkprofiles',
            json_encode([$d->framework->get('id') => terms::HIGHER_ED]),
            'report_evidencereporter'
        );
        $this->assertSame(terms::HIGHER_ED, terms::for_course($courseid));
        $this->assertSame(terms::AU_VET, terms::for_course((int) $this->getDataGenerator()->create_course()->id));
        // RA and LLN defaults aren't offered where reasonable adjustments aren't recorded.
        $context = \context_course::instance($courseid);
        $this->assertFalse(declaration_defaults::can_manage($context));
        set_config('frameworkprofiles', '', 'report_evidencereporter');
        $this->assertTrue(declaration_defaults::can_manage($context));
    }

    /**
     * Learners get Appeals in the course menu, and Work placements once they have one. Staff don't: theirs are in Reports.
     */
    public function test_learner_links(): void {
        $d = $this->setup_data();
        $courseid = (int) $d->course->id;
        $this->setUser($d->learner);
        $this->assertSame(['evidencereporterappeals'], array_keys(hook_callbacks::learner_links($courseid)));
        $other = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($d->learner->id, $other->id, 'student');
        $this->assertSame([], hook_callbacks::learner_links((int) $other->id), 'No units delivered');
        $this->setUser($d->teacher);
        $this->assertSame([], hook_callbacks::learner_links($courseid));
    }
}
