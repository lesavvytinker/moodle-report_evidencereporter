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

namespace report_evidencereporter\local;

#[\PHPUnit\Framework\Attributes\CoversClass(credentials::class)]
/**
 * Tests for assessor credentials read from custom profile fields.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\credentials
 */
final class credentials_test extends \advanced_testcase {
    /**
     * Set up the profile fields an RTO would use, and an assessor with values in them.
     *
     * @param int $visible Visibility of the credential fields
     * @return \stdClass The assessor
     */
    private function setup_assessor(int $visible = PROFILE_VISIBLE_ALL): \stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/user/profile/lib.php');
        $generator = $this->getDataGenerator();
        $generator->create_custom_profile_field(['datatype' => 'text', 'shortname' => 'cred_tae',
            'name' => 'Training credential', 'visible' => $visible]);
        $generator->create_custom_profile_field(['datatype' => 'text', 'shortname' => 'cred_vocational',
            'name' => 'Vocational competency', 'visible' => $visible]);
        $generator->create_custom_profile_field(['datatype' => 'checkbox', 'shortname' => 'cred_validator',
            'name' => 'Approved validator', 'visible' => $visible]);
        $generator->create_custom_profile_field(['datatype' => 'datetime', 'shortname' => 'cred_currency_due',
            'name' => 'Currency review due', 'visible' => $visible, 'param1' => 2000, 'param2' => 2050]);
        $assessor = $generator->create_user(['firstname' => 'Priya', 'lastname' => 'Raman']);
        profile_save_data((object) ['id' => $assessor->id, 'profile_field_cred_tae' => 'TAE40122',
            'profile_field_cred_vocational' => '', 'profile_field_cred_validator' => 1,
            'profile_field_cred_currency_due' => make_timestamp(2027, 6, 30)]);
        set_config('credentialfields', 'cred_tae,cred_vocational,cred_validator', 'report_evidencereporter');
        set_config('credentialduefield', 'cred_currency_due', 'report_evidencereporter');
        credentials::reset_cache();
        return $assessor;
    }

    /**
     * Nothing set up: nothing shows.
     */
    public function test_not_configured(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $assessor = $this->getDataGenerator()->create_user();
        $this->assertFalse(credentials::enabled());
        $info = credentials::for_assessor((int) $assessor->id, time());
        $this->assertSame('', $info->text);
        $this->assertNull($info->status);
        $this->assertSame('', credentials::plain((int) $assessor->id, time()));
    }

    /**
     * The chosen fields show in order, empty ones are left out, checkboxes read Yes or No.
     */
    public function test_values(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $assessor = $this->setup_assessor();
        $this->assertTrue(credentials::enabled());
        $this->assertSame(
            ['Training credential' => 'TAE40122', 'Approved validator' => 'Yes'],
            credentials::values((int) $assessor->id)
        );
        $this->assertSame([], credentials::values(0));
        $info = credentials::for_assessor((int) $assessor->id, make_timestamp(2027, 1, 15));
        $this->assertSame('Training credential: TAE40122; Approved validator: Yes', $info->text);
    }

    /**
     * Currency status: current up to and including the due date, then lapsed; missing with no date.
     */
    public function test_status(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $assessor = $this->setup_assessor();
        $id = (int) $assessor->id;
        $this->assertSame(credentials::CURRENT, credentials::status($id, make_timestamp(2027, 1, 15)));
        $this->assertSame(credentials::CURRENT, credentials::status($id, make_timestamp(2027, 6, 30, 17, 0)));
        $this->assertSame(credentials::LAPSED, credentials::status($id, make_timestamp(2027, 7, 1, 9, 0)));

        $info = credentials::for_assessor($id, make_timestamp(2027, 7, 1, 9, 0));
        $this->assertTrue($info->lapsed);
        $this->assertSame(get_string('credentiallapsed', 'report_evidencereporter'), $info->statustext);
        $this->assertStringEndsWith(' - ' . $info->statustext, credentials::plain($id, make_timestamp(2027, 7, 1, 9, 0)));

        // An assessor with no due date recorded.
        $other = $this->getDataGenerator()->create_user();
        $this->assertSame(credentials::MISSING, credentials::status((int) $other->id, time()));
        $this->assertTrue(credentials::for_assessor((int) $other->id, time())->missing);

        // No due date field set up: no status at all.
        set_config('credentialduefield', '', 'report_evidencereporter');
        credentials::reset_cache();
        $this->assertNull(credentials::status($id, make_timestamp(2027, 7, 1)));
    }

    /**
     * Fields hidden from everyone show to admins, not to other users.
     */
    public function test_visibility(): void {
        $this->resetAfterTest();
        $assessor = $this->setup_assessor(PROFILE_VISIBLE_NONE);
        $this->setAdminUser();
        $this->assertNotEmpty(credentials::values((int) $assessor->id));

        $this->setUser($this->getDataGenerator()->create_user());
        credentials::reset_cache();
        $this->assertSame([], credentials::values((int) $assessor->id));
        $this->assertNull(credentials::status((int) $assessor->id, time()));
    }

    /**
     * The settings list every profile field, and only date fields for the due date.
     */
    public function test_choices(): void {
        $this->resetAfterTest();
        $this->setup_assessor();
        $this->assertArrayHasKey('cred_tae', credentials::field_choices());
        $this->assertArrayHasKey('cred_currency_due', credentials::field_choices());
        $dates = credentials::date_field_choices();
        $this->assertArrayHasKey('', $dates);
        $this->assertArrayHasKey('cred_currency_due', $dates);
        $this->assertArrayNotHasKey('cred_tae', $dates);
    }

    /**
     * The assessor behind a row: the user recorded on the evidence first, then the grader of the latest row.
     */
    public function test_assessor_userid(): void {
        $this->resetAfterTest();
        $this->assertSame(5, assessor::userid((object) ['assessorid' => 5, 'graderid' => 7]));
        $this->assertSame(0, assessor::userid((object) ['assessorid' => null, 'graderid' => 7, 'islatest' => 0]));
        $this->assertSame(0, assessor::userid((object) ['assessorid' => null, 'graderid' => null]));
    }
}
