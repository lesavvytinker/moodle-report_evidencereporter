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

use moodle_url;
use stdClass;

/**
 * The emails Evidence Reporter sends, with wording site administrators can change.
 *
 * Each email is built from parts. A site-wide header, sign-off and footer, and each email's subject, message and
 * (optionally) its own sign-off, are editable text with placeholders such as {name}. The details and links each email
 * carries are locked: they're added by Evidence Reporter after the message, can't be edited or removed, and no
 * placeholder gives a link, so a template can't point anyone elsewhere. Text an administrator writes is sent as text
 * (escaped in the HTML version), never as markup.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class email_templates {
    /** @var array email => placeholders its subject and message can use, in order. */
    public const EMAILS = [
        'reviewrequested' => ['name', 'course', 'version', 'by'],
        'reviewapproved' => ['name', 'course', 'version', 'by'],
        'reviewchanges' => ['name', 'course', 'version', 'by', 'checks'],
        'allconfirmed' => ['name'],
        'validationconfirm' => ['name'],
        'actionassigned' => ['from', 'due'],
        'toolchanged' => ['name', 'course', 'reviewed'],
        'unreviewed' => ['name', 'course'],
        'toolgap' => ['sender', 'activity', 'course'],
        'bulkready' => ['filename', 'days'],
        'dailysummary' => ['count'],
        'supervisorlink' => ['learner', 'workplace', 'course', 'linkdays'],
        'appeallodged' => ['learner', 'name', 'course', 'due'],
        'appealassigned' => ['learner', 'name', 'course', 'due'],
        'appealdecided' => ['name', 'course', 'outcome'],
        'notarchived' => ['course'],
        'archiveready' => ['course'],
        'archiveincomplete' => ['course'],
        'archivedownload' => ['course', 'days'],
    ];
    /** @var string[] Placeholders every email can use. */
    public const COMMON = ['recipient', 'site', 'org'];
    /** @var string Default colour of the HTML email's top bar. */
    public const COLOUR = '#2f4a5f';

    /**
     * An email's editable parts: as customised, or the defaults.
     *
     * @param string $email
     * @return stdClass {subject, message, signoff, customised: bool}
     */
    public static function get(string $email): stdClass {
        self::check($email);
        $subject = (string) get_config('report_evidencereporter', 'email_' . $email . '_subject');
        $message = (string) get_config('report_evidencereporter', 'email_' . $email . '_message');
        $signoff = (string) get_config('report_evidencereporter', 'email_' . $email . '_signoff');
        return (object) [
            'subject' => $subject !== '' ? $subject : self::default_text($email, 'subject'),
            'message' => $message !== '' ? $message : self::default_text($email, 'message'),
            'signoff' => $signoff,
            'customised' => $subject !== '' || $message !== '' || $signoff !== '',
        ];
    }

    /**
     * An email's default subject or message.
     *
     * @param string $email
     * @param string $part subject or message
     * @return string
     */
    public static function default_text(string $email, string $part): string {
        return get_string('email_' . $email . '_' . $part, 'report_evidencereporter');
    }

    /**
     * Save an email's wording. Text the same as the default is saved as "use the default", so later improvements to the
     * default reach it.
     *
     * @param string $email
     * @param stdClass $data subject, message, signoff
     */
    public static function save(string $email, stdClass $data): void {
        self::check($email);
        foreach (['subject', 'message'] as $part) {
            $text = self::tidy((string) ($data->$part ?? ''));
            set_config(
                'email_' . $email . '_' . $part,
                $text === self::default_text($email, $part) ? '' : $text,
                'report_evidencereporter'
            );
        }
        set_config('email_' . $email . '_signoff', self::tidy((string) ($data->signoff ?? '')), 'report_evidencereporter');
    }

    /**
     * Put an email back to its default wording.
     *
     * @param string $email
     */
    public static function reset(string $email): void {
        self::check($email);
        foreach (['subject', 'message', 'signoff'] as $part) {
            unset_config('email_' . $email . '_' . $part, 'report_evidencereporter');
        }
    }

    /**
     * The site-wide parts: header, sign-off, footer, colour, and whether to send an HTML version.
     *
     * @return stdClass
     */
    public static function site(): stdClass {
        $colour = (string) get_config('report_evidencereporter', 'emailcolour');
        return (object) [
            'header' => (string) get_config('report_evidencereporter', 'emailheader'),
            'signoff' => (string) get_config('report_evidencereporter', 'emailsignoff'),
            'footer' => (string) get_config('report_evidencereporter', 'emailfooter'),
            'colour' => preg_match('/^#[0-9a-f]{6}$/i', $colour) ? $colour : self::COLOUR,
            'html' => get_config('report_evidencereporter', 'emailhtml') !== '0',
        ];
    }

    /**
     * Save the site-wide parts.
     *
     * @param stdClass $data header, signoff, footer, colour, html
     */
    public static function save_site(stdClass $data): void {
        foreach (['header', 'signoff', 'footer'] as $part) {
            set_config('email' . $part, self::tidy((string) ($data->$part ?? '')), 'report_evidencereporter');
        }
        $colour = trim((string) ($data->colour ?? ''));
        set_config(
            'emailcolour',
            preg_match('/^#[0-9a-f]{6}$/i', $colour) ? strtolower($colour) : '',
            'report_evidencereporter'
        );
        set_config('emailhtml', empty($data->html) ? '0' : '1', 'report_evidencereporter');
    }

    /**
     * Whether text has a link of its own (a web address or a link tag). Templates can't: the links in an email are
     * Evidence Reporter's, locked. A plain email address (a contact in a sign-off) is fine.
     *
     * @param string $text
     * @return bool
     */
    public static function has_link(string $text): bool {
        $pattern = '~(https?://|ftp://|www\.|mailto:|<\s*a\b|'
            . '\b[a-z0-9-]+\.(com|org|net|edu|gov|au|io|co|info|biz)(\.[a-z]{2})?/)~i';
        return (bool) preg_match($pattern, $text);
    }

    /**
     * Fill in placeholders: only the email's own and the common ones; anything else in braces is left as typed.
     *
     * @param string $text
     * @param array $values placeholder => value
     * @param string[] $allowed
     * @return string
     */
    public static function render(string $text, array $values, array $allowed): string {
        return preg_replace_callback('/\{([a-z]+)\}/', function ($m) use ($values, $allowed) {
            return in_array($m[1], $allowed, true) && array_key_exists($m[1], $values) ? (string) $values[$m[1]] : $m[0];
        }, $text);
    }

    /**
     * Placeholders an email can use.
     *
     * @param string $email
     * @return string[]
     */
    public static function placeholders(string $email): array {
        self::check($email);
        return array_merge(self::EMAILS[$email], self::COMMON);
    }

    /**
     * Build an email.
     *
     * @param string $email One of EMAILS
     * @param array $values placeholder => value (plain text)
     * @param array $locked The details and links: each [label, value] (text), [label, url] (a moodle_url) or [text]
     * @param stdClass|null $recipient The user it goes to
     * @return stdClass {subject, text, html}
     */
    public static function compose(string $email, array $values, array $locked, ?stdClass $recipient = null): stdClass {
        global $SITE;
        $parts = self::get($email);
        $site = self::site();
        $values += [
            'recipient' => $recipient ? $recipient->firstname : '',
            'site' => format_string($SITE->fullname),
            'org' => branding::get_orgname() ?: format_string($SITE->fullname),
        ];
        $allowed = self::placeholders($email);
        $subject = trim(preg_replace('/\s+/', ' ', self::render($parts->subject, $values, $allowed)));
        $header = trim(self::render($site->header, $values, $allowed));
        $message = trim(self::render($parts->message, $values, $allowed));
        $signoff = trim(self::render($parts->signoff !== '' ? $parts->signoff : $site->signoff, $values, $allowed));
        $footer = trim(self::render($site->footer, $values, $allowed));

        // Plain text.
        $lockedtext = [];
        foreach ($locked as $item) {
            if (count($item) === 1) {
                $lockedtext[] = (string) $item[0];
            } else {
                [$label, $value] = $item;
                $lockedtext[] = $label . ': ' . ($value instanceof moodle_url ? $value->out(false) : $value);
            }
        }
        $text = implode("\n\n", array_filter([$header, $message, implode("\n", $lockedtext), $signoff,
            $footer !== '' ? "--\n" . $footer : '']));

        // HTML: the editable parts as escaped text, the locked details in a box with real links.
        $para = fn(string $t, string $style = '') => $t === '' ? '' : '<p style="margin:0 0 14px;' . $style . '">'
            . nl2br(s($t)) . '</p>';
        $rows = '';
        foreach ($locked as $item) {
            if (count($item) === 1) {
                $rows .= '<tr><td colspan="2" style="padding:4px 0;">' . nl2br(s((string) $item[0])) . '</td></tr>';
                continue;
            }
            [$label, $value] = $item;
            $cell = $value instanceof moodle_url
                ? '<a href="' . s($value->out(false)) . '" style="color:' . $site->colour . ';">' . s($label) . '</a>'
                : nl2br(s((string) $value));
            $rows .= $value instanceof moodle_url
                ? '<tr><td colspan="2" style="padding:4px 0;">' . $cell . '</td></tr>'
                : '<tr><td style="padding:4px 12px 4px 0;color:#5f6b76;vertical-align:top;white-space:nowrap;">' . s($label)
                    . '</td><td style="padding:4px 0;">' . $cell . '</td></tr>';
        }
        $org = $values['org'];
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#222;'
            . 'max-width:640px;">'
            . '<div style="background:' . $site->colour . ';color:#fff;padding:12px 18px;font-size:16px;font-weight:bold;">'
            . s($org) . '</div><div style="padding:18px;border:1px solid #e3e6e9;border-top:0;">'
            . $para($header, 'color:#5f6b76;')
            . $para($message)
            . ($rows ? '<table cellpadding="0" cellspacing="0" style="width:100%;margin:6px 0 16px;padding:10px 14px;'
                . 'background:#f5f7f9;border:1px solid #e3e6e9;">' . $rows . '</table>' : '')
            . $para($signoff)
            . ($footer !== '' ? '<p style="margin:18px 0 0;padding-top:10px;border-top:1px solid #e3e6e9;font-size:12px;'
                . 'color:#5f6b76;">' . nl2br(s($footer)) . '</p>' : '')
            . '</div></div>';
        return (object) ['subject' => $subject, 'text' => $text, 'html' => $site->html ? $html : ''];
    }

    /**
     * Made-up values and details for previewing an email.
     *
     * @param string $email
     * @return array [values, locked]
     */
    public static function sample(string $email): array {
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
        $values = ['name' => 'Assessment 1: Service program plan', 'course' => 'CHCCCS007 Develop and implement service '
            . 'programs', 'version' => '1.0', 'by' => 'Colin Builder', 'checks' => $str('preusecheck_validity'),
            'from' => 'Pre-use review: Assessment 1', 'due' => dates::date(time() + 14 * DAYSECS),
            'reviewed' => dates::date(time() - 30 * DAYSECS), 'sender' => 'Asha Assessor', 'activity' => 'Assessment 1',
            'filename' => 'Evidence packs.zip', 'days' => 7, 'count' => 3, 'learner' => 'Ellie Learner',
            'workplace' => 'Sunshine Coast Community Care', 'linkdays' => 30, 'outcome' => 'Upheld'];
        $url = new moodle_url('/report/evidencereporter/validation.php');
        $locked = self::locked_sample($email, $values, $url);
        return [$values, $locked];
    }

    /**
     * Sample locked details for a preview.
     *
     * @param string $email
     * @param array $v Sample values
     * @param moodle_url $url A link
     * @return array
     */
    private static function locked_sample(string $email, array $v, moodle_url $url): array {
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
        $tool = [$str('emaill_tool'), $v['name'] . ' (' . $v['version'] . '), ' . $v['course']];
        switch ($email) {
            case 'reviewrequested':
                return [$tool, [$str('emaill_opentool'), $url], [$str('emaill_sheet'), $url], [$str('emaill_guide'), $url],
                    [$str('emaill_mapping'), $url], [$str('emaill_startreview'), $url]];
            case 'reviewapproved':
                return [$tool, [$str('emaill_outcome'), $str('emaill_approved')], [$str('emaill_openreview'), $url],
                    [$str('emaill_opentool'), $url]];
            case 'reviewchanges':
                return [$tool, [$str('emaill_notmet'), $v['checks']], [$str('emaill_openreview'), $url],
                    [$str('emaill_opentool'), $url]];
            case 'allconfirmed':
            case 'validationconfirm':
                return [[$str('emaill_record'), $v['from']], [$str('emaill_openrecord'), $url]];
            case 'actionassigned':
                return [[$str('emaill_action'), 'Add a second observation for criterion 1.1.'], [$str('emaill_from'), $v['from']],
                    [$str('emaill_due'), $v['due']], [$str('emaill_openregister'), $url]];
            case 'toolchanged':
                return [$tool, [$str('emaill_changed'), 'Rubric'], [$str('emaill_reviewedon'), $v['reviewed']],
                    [$str('emaill_openreview'), $url]];
            case 'unreviewed':
                return [$tool, [$str('emaill_opentool'), $url], [$str('emaill_startreview'), $url]];
            case 'toolgap':
                return [[$str('emaill_missing'), 'Tool version, Reviewed before use on'], [$str('emaill_editsettings'), $url]];
            case 'bulkready':
                return [[$str('emaill_file'), $v['filename'] . ' (12 learners)'], [$str('emaill_download'), $url]];
            case 'supervisorlink':
                return [[$str('plclearner'), $v['learner']], [$str('plcworkplace'), $v['workplace']],
                    [$str('plccourse'), $v['course']], [$str('plcwaitingcount'), '3'], [$str('emaill_plcopen'), $url],
                    [$str('plclinkuntil'), dates::date(time() + 30 * DAYSECS)]];
            case 'appeallodged':
            case 'appealassigned':
                return [[$str('appealdecision'), 'Not satisfactory, Asha Assessor, 12 March 2027'],
                    [$str('appealgrounds'), 'I answered question 4 as the case study asked.'], [$str('appealdue'), $v['due']],
                    [$str('emaill_openappeal'), $url]];
            case 'notarchived':
                return [[$str('archivecourse'), $v['course']], [$str('emaill_openarchives'), $url]];
            case 'archiveready':
            case 'archiveincomplete':
                return [[$str('archivecourse'), $v['course']], [$str('archivelearners'), $str('bulkcounts', [
                    'included' => $email === 'archiveready' ? 24 : 23, 'total' => 24])], [$str('emaill_openarchive'), $url]];
            case 'archivedownload':
                return [[$str('archivecourse'), $v['course']], [$str('archivefiles'), '3 (' . display_size(5 * 1024 ** 3) . ')'],
                    [$str('emaill_download'), $url]];
            case 'appealdecided':
                return [[$str('appealoutcome'), 'The answer to question 4 meets the criterion.'],
                    [$str('appealnextsteps'), 'Reassessed by Ben Assessor by 2 April 2027.'], [$str('emaill_openappeal'), $url]];
            case 'dailysummary':
                return [[$str('sum_section_marking')], ['- CHCCCS007 T1 2027: 2 waiting over 14 days'],
                    [$str('emaill_openmarking'), $url]];
        }
        return [];
    }

    /**
     * Throw for an email that doesn't exist.
     *
     * @param string $email
     */
    private static function check(string $email): void {
        if (!array_key_exists($email, self::EMAILS)) {
            throw new \coding_exception('Unknown email ' . $email);
        }
    }

    /**
     * Line endings made consistent and the ends trimmed.
     *
     * @param string $text
     * @return string
     */
    private static function tidy(string $text): string {
        return trim(str_replace("\r\n", "\n", $text));
    }
}
