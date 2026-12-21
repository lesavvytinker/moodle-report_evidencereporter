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

/**
 * Tests for the emails' editable wording, with their details and links locked.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\email_templates
 * @covers     \report_evidencereporter\local\notifications
 */
final class email_templates_test extends \advanced_testcase {
    /**
     * Every email has a default subject, message, a name and who it goes to; the preview builds.
     */
    public function test_defaults(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        foreach (array_keys(email_templates::EMAILS) as $email) {
            $t = email_templates::get($email);
            $this->assertNotSame('', $t->subject, $email);
            $this->assertNotSame('', $t->message, $email);
            $this->assertFalse($t->customised);
            $this->assertNotSame('', get_string('email_' . $email, 'report_evidencereporter'));
            $this->assertNotSame('', get_string('emailto_' . $email, 'report_evidencereporter'));
            foreach (email_templates::placeholders($email) as $p) {
                $this->assertNotSame('', get_string('emailph_' . $p, 'report_evidencereporter'));
            }
            [$values, $locked] = email_templates::sample($email);
            $built = email_templates::compose($email, $values, $locked);
            $this->assertStringNotContainsString('{', $built->subject, $email . ': every placeholder filled in');
            $this->assertNotSame('', $built->html);
        }
    }

    /**
     * Wording changed: placeholders filled in (only the email's own), the locked details and links always added after
     * the message, the site's header, sign-off and footer, text escaped in HTML, and back to the default.
     */
    public function test_custom_wording(): void {
        $this->resetAfterTest();
        email_templates::save('reviewrequested', (object) [
            'subject' => 'Review please: {name} <b>now</b>',
            'message' => "Hi {recipient},\n{by} finished {name}. {checks} {unknown}",
            'signoff' => '',
        ]);
        email_templates::save_site((object) ['header' => 'Hinterland Training (RTO 12345)', 'signoff' => 'Kind regards,'
            . "\nCompliance team (compliance@example.com)", 'footer' => 'Hinterland Training, Nambour QLD', 'colour' => '#123456',
            'html' => 1]);
        $t = email_templates::get('reviewrequested');
        $this->assertTrue($t->customised);
        $url = new \moodle_url('/report/evidencereporter/validation.php', ['id' => 5]);
        $mia = (object) ['firstname' => 'Mia'];
        $built = email_templates::compose('reviewrequested', ['name' => 'Assessment 1', 'by' => 'Colin Builder',
            'course' => 'CHCCCS007', 'version' => '1.0'], [['Tool', 'Assessment 1'], ['Start the pre-use review', $url]], $mia);
        $this->assertSame('Review please: Assessment 1 <b>now</b>', $built->subject);
        $this->assertStringContainsString("Hi Mia,\nColin Builder finished Assessment 1. {checks} {unknown}", $built->text);
        $this->assertStringContainsString('Start the pre-use review: ' . $url->out(false), $built->text);
        // Order: header, message, details, sign-off, footer.
        $positions = array_map(fn($t) => strpos($built->text, $t), ['Hinterland Training (RTO', 'Hi Mia', 'Tool: Assessment 1',
            'Kind regards', 'Nambour QLD']);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
        $this->assertStringContainsString('href="' . s($url->out(false)) . '"', $built->html);
        $this->assertStringContainsString('#123456', $built->html);
        $this->assertStringNotContainsString('<b>now</b>', $built->html);

        // The email's own sign-off wins over the site's.
        email_templates::save('reviewrequested', (object) ['subject' => $t->subject, 'message' => $t->message,
            'signoff' => 'Thanks, Mia']);
        $built = email_templates::compose('reviewrequested', [], []);
        $this->assertStringContainsString('Thanks, Mia', $built->text);
        $this->assertStringNotContainsString('Kind regards', $built->text);

        // Text the same as the default is kept as the default.
        email_templates::reset('reviewrequested');
        $this->assertFalse(email_templates::get('reviewrequested')->customised);
        $default = email_templates::get('allconfirmed');
        email_templates::save('allconfirmed', (object) ['subject' => $default->subject, 'message' => $default->message,
            'signoff' => '']);
        $this->assertFalse(email_templates::get('allconfirmed')->customised);

        // HTML version off: plain text only.
        email_templates::save_site((object) ['header' => '', 'signoff' => '', 'footer' => '', 'colour' => 'red', 'html' => 0]);
        $this->assertSame('', email_templates::compose('allconfirmed', ['name' => 'X'], [])->html);
        $this->assertSame(email_templates::COLOUR, email_templates::site()->colour);
    }

    /**
     * Templates can't carry links of their own; an email address is fine.
     */
    public function test_has_link(): void {
        $this->assertTrue(email_templates::has_link('See https://example.com'));
        $this->assertTrue(email_templates::has_link('www.example.com'));
        $this->assertTrue(email_templates::has_link('Go to example.com.au/login'));
        $this->assertTrue(email_templates::has_link('<a href="x">here</a>'));
        $this->assertFalse(email_templates::has_link('Questions? compliance@example.com.au'));
        $this->assertFalse(email_templates::has_link("Kind regards,\nCompliance team"));
    }

    /**
     * A sent email uses the site's wording, with the locked link, and an HTML version.
     */
    public function test_sent(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user(['firstname' => 'Colin']);
        email_templates::save('actionassigned', (object) ['subject' => 'Over to you, {recipient}: {from}',
            'message' => 'Please action this by {due}.', 'signoff' => '']);
        $sink = $this->redirectMessages();
        $this->assertTrue(notifications::action_assigned('c1', (int) $user->id, 'Rewrite Part B', 0, 'Assessment 1 review'));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame('Over to you, Colin: Assessment 1 review', $messages[0]->subject);
        $this->assertStringContainsString('Please action this by no due date.', $messages[0]->fullmessage);
        $this->assertStringContainsString('Rewrite Part B', $messages[0]->fullmessage);
        $this->assertStringContainsString('improvements.php', $messages[0]->fullmessage);
        $this->assertStringContainsString('improvements.php', $messages[0]->fullmessagehtml);
    }
}
