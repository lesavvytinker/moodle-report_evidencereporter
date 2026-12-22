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

use context_course;
use moodle_url;
use stdClass;

/**
 * Work placements: a learner's hours at a workplace, confirmed by their workplace supervisor.
 *
 * Staff set up the placement, including the supervisor's email address (learners can't change it, so they can't send
 * the link to themselves). The learner (or staff) logs hours, one entry per shift or day. The supervisor gets a link by
 * email that opens one page, for this learner's placement only, with no Moodle account: they confirm each entry (or
 * correct the hours, or query it), add a report on the learner if they like, type their name and make a declaration.
 * Each sign-off is kept with the time, IP address and a SHA-256 fingerprint of what was signed, and confirmed entries
 * are locked. The supervisor is collecting supplementary (third-party) evidence: an assessor then verifies the
 * supervisor and the hours, and makes the judgement.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class placements {
    /** @var string Placements. */
    public const TABLE = 'report_evidencereporter_plc';
    /** @var string Hours entries. */
    public const ENTRIES = 'report_evidencereporter_plce';
    /** @var string Supervisor sign-offs. */
    public const SIGNOFFS = 'report_evidencereporter_plcs';

    /** @var int Entry waiting for the supervisor. */
    public const WAITING = 0;
    /** @var int Entry confirmed by the supervisor (locked). */
    public const CONFIRMED = 1;
    /** @var int Entry queried by the supervisor: back to the learner to fix. */
    public const QUERIED = 2;

    /** @var int Days a supervisor's link works, unless the site sets otherwise. */
    public const LINK_DAYS = 30;
    /** @var int Most hours one entry can hold. */
    public const MAX_ENTRY_MINUTES = 24 * 60;

    /**
     * A placement.
     *
     * @param int $id
     * @return stdClass|null
     */
    public static function get(int $id): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $id]) ?: null;
    }

    /**
     * Placements in a course, optionally for one learner, by learner then start date.
     *
     * @param int $courseid
     * @param int $userid 0 for every learner
     * @return stdClass[] id => placement
     */
    public static function for_course(int $courseid, int $userid = 0): array {
        global $DB;
        $params = ['courseid' => $courseid];
        if ($userid) {
            $params['userid'] = $userid;
        }
        return $DB->get_records(self::TABLE, $params, 'userid, startdate, id');
    }

    /**
     * May the user manage placements in the course (set them up, send links, see everyone's, verify)?
     *
     * @param int $courseid
     * @param int|null $userid
     * @return bool
     */
    public static function can_manage(int $courseid, ?int $userid = null): bool {
        return has_capability('report/evidencereporter:placements', context_course::instance($courseid), $userid);
    }

    /**
     * May the current user see this placement? Staff who manage placements, or the learner whose placement it is.
     *
     * @param stdClass $placement
     * @return bool
     */
    public static function can_view(stdClass $placement): bool {
        global $USER;
        return self::can_manage((int) $placement->courseid) || (int) $placement->userid === (int) $USER->id;
    }

    /**
     * May the current user add or change hours on this placement? Staff, or the learner with the capability to log.
     *
     * @param stdClass $placement
     * @return bool
     */
    public static function can_log(stdClass $placement): bool {
        global $USER;
        if (self::can_manage((int) $placement->courseid)) {
            return true;
        }
        return (int) $placement->userid === (int) $USER->id
            && has_capability('report/evidencereporter:logplacement', context_course::instance($placement->courseid));
    }

    /**
     * Add or update a placement.
     *
     * @param stdClass $data courseid, userid, workplace, supervisorname, supervisoremail, supervisorrole,
     *     supervisorphone, startdate, enddate, minutesrequired, notes (and id to update)
     * @return int The placement's id
     */
    public static function save(stdClass $data): int {
        global $DB, $USER;
        $now = time();
        $record = (object) [
            'workplace' => trim((string) $data->workplace),
            'supervisorname' => trim((string) $data->supervisorname),
            'supervisoremail' => trim(\core_text::strtolower((string) $data->supervisoremail)),
            'supervisorrole' => trim((string) ($data->supervisorrole ?? '')),
            'supervisorphone' => trim((string) ($data->supervisorphone ?? '')),
            'startdate' => (int) ($data->startdate ?? 0),
            'enddate' => (int) ($data->enddate ?? 0),
            'minutesrequired' => max(0, (int) ($data->minutesrequired ?? 0)),
            'notes' => trim((string) ($data->notes ?? '')),
            'timemodified' => $now,
        ];
        if ($record->workplace === '' || $record->supervisorname === '' || !validate_email($record->supervisoremail)) {
            throw new \invalid_parameter_exception('Workplace, supervisor name and a valid email are needed');
        }
        if (!empty($data->id)) {
            $existing = $DB->get_record(self::TABLE, ['id' => $data->id], '*', MUST_EXIST);
            $record->id = $existing->id;
            // A new supervisor address: the old link must not keep working.
            if ($existing->supervisoremail !== $record->supervisoremail) {
                $record->tokenhash = null;
                $record->tokenexpires = 0;
            }
            $DB->update_record(self::TABLE, $record);
            return (int) $existing->id;
        }
        $record->courseid = (int) $data->courseid;
        $record->userid = (int) $data->userid;
        $record->createdby = (int) $USER->id;
        $record->timecreated = $now;
        return (int) $DB->insert_record(self::TABLE, $record);
    }

    /**
     * Delete a placement with its entries and sign-offs.
     *
     * @param int $id
     */
    public static function delete(int $id): void {
        global $DB;
        $DB->delete_records(self::ENTRIES, ['placementid' => $id]);
        $DB->delete_records(self::SIGNOFFS, ['placementid' => $id]);
        $DB->delete_records(self::TABLE, ['id' => $id]);
    }

    /**
     * Delete every placement in a course (the course was deleted), or the given learners' placements.
     *
     * @param int $courseid
     * @param int[]|null $userids null for everyone
     */
    public static function delete_for_course(int $courseid, ?array $userids = null): void {
        global $DB;
        $params = ['courseid' => $courseid];
        $placements = $DB->get_records(self::TABLE, $params, '', 'id, userid');
        foreach ($placements as $placement) {
            if ($userids === null || in_array((int) $placement->userid, $userids, true)) {
                self::delete((int) $placement->id);
            }
        }
    }

    /**
     * Staff who did something with a course's placements become anonymous (0): who set them up, made a link, logged
     * hours or verified.
     *
     * @param int $courseid
     * @param int[] $userids
     */
    public static function anonymise_staff(int $courseid, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        $ids = array_keys(self::for_course($courseid));
        if (!$ids) {
            return;
        }
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        [$pin, $pparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'p');
        foreach (['createdby', 'tokenby', 'verifiedby'] as $field) {
            $DB->set_field_select(self::TABLE, $field, 0, "id $pin AND $field $uin", $pparams + $uparams);
        }
        $DB->set_field_select(self::ENTRIES, 'enteredby', 0, "placementid $pin AND enteredby $uin", $pparams + $uparams);
    }

    /**
     * A placement's hours entries, in date order.
     *
     * @param int $placementid
     * @return stdClass[]
     */
    public static function entries(int $placementid): array {
        global $DB;
        return $DB->get_records(self::ENTRIES, ['placementid' => $placementid], 'entrydate, id');
    }

    /**
     * A placement's sign-offs, oldest first.
     *
     * @param int $placementid
     * @return stdClass[]
     */
    public static function signoffs(int $placementid): array {
        global $DB;
        return $DB->get_records(self::SIGNOFFS, ['placementid' => $placementid], 'timesigned, id');
    }

    /**
     * Log hours.
     *
     * @param int $placementid
     * @param int $entrydate
     * @param int $minutes
     * @param string $activities
     * @return int The entry's id
     */
    public static function add_entry(int $placementid, int $entrydate, int $minutes, string $activities): int {
        global $DB, $USER;
        self::check_minutes($minutes);
        $now = time();
        return (int) $DB->insert_record(self::ENTRIES, (object) [
            'placementid' => $placementid,
            'entrydate' => $entrydate,
            'minutes' => $minutes,
            'activities' => trim($activities),
            'enteredby' => (int) $USER->id,
            'status' => self::WAITING,
            'confirmedminutes' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Change an entry that hasn't been confirmed. A queried entry goes back to waiting for the supervisor.
     *
     * @param int $entryid
     * @param int $entrydate
     * @param int $minutes
     * @param string $activities
     */
    public static function update_entry(int $entryid, int $entrydate, int $minutes, string $activities): void {
        global $DB;
        self::check_minutes($minutes);
        $entry = $DB->get_record(self::ENTRIES, ['id' => $entryid], '*', MUST_EXIST);
        if ((int) $entry->status === self::CONFIRMED) {
            throw new \moodle_exception('plcentrylocked', 'report_evidencereporter');
        }
        $DB->update_record(self::ENTRIES, (object) [
            'id' => $entry->id,
            'entrydate' => $entrydate,
            'minutes' => $minutes,
            'activities' => trim($activities),
            'status' => self::WAITING,
            'timemodified' => time(),
        ]);
    }

    /**
     * Delete an entry that hasn't been confirmed.
     *
     * @param int $entryid
     */
    public static function delete_entry(int $entryid): void {
        global $DB;
        $entry = $DB->get_record(self::ENTRIES, ['id' => $entryid], '*', MUST_EXIST);
        if ((int) $entry->status === self::CONFIRMED) {
            throw new \moodle_exception('plcentrylocked', 'report_evidencereporter');
        }
        $DB->delete_records(self::ENTRIES, ['id' => $entry->id]);
    }

    /**
     * Totals for a placement, in minutes: logged, confirmed by the supervisor, waiting, queried; and the share of the
     * hours required that are confirmed.
     *
     * @param stdClass $placement
     * @param stdClass[]|null $entries Its entries, if already loaded
     * @return stdClass {logged, confirmed, waiting, queried, required, percent (null when no hours are required)}
     */
    public static function totals(stdClass $placement, ?array $entries = null): stdClass {
        $entries ??= self::entries((int) $placement->id);
        $totals = (object) ['logged' => 0, 'confirmed' => 0, 'waiting' => 0, 'queried' => 0,
            'required' => (int) $placement->minutesrequired, 'percent' => null];
        foreach ($entries as $entry) {
            $totals->logged += (int) $entry->minutes;
            switch ((int) $entry->status) {
                case self::CONFIRMED:
                    $totals->confirmed += (int) $entry->confirmedminutes;
                    break;
                case self::QUERIED:
                    $totals->queried += (int) $entry->minutes;
                    break;
                default:
                    $totals->waiting += (int) $entry->minutes;
            }
        }
        if ($totals->required > 0) {
            $totals->percent = (int) min(100, floor($totals->confirmed * 100 / $totals->required));
        }
        return $totals;
    }

    /**
     * Read hours as typed: 7.5, 7,5, 7:30, 7h30 or 7h. Null when it can't be read or is out of range.
     *
     * @param string $text
     * @return int|null Minutes
     */
    public static function parse_hours(string $text): ?int {
        $text = \core_text::strtolower(trim(str_replace(' ', '', $text)));
        if (preg_match('/^(\d{1,2})(?:[:h](\d{1,2})?)?(?:m|min)?$/', $text, $m) && strpbrk($text, ':h') !== false) {
            $minutes = (int) $m[1] * 60 + (int) ($m[2] ?? 0);
            if (isset($m[2]) && (int) $m[2] >= 60) {
                return null;
            }
        } else if (preg_match('/^\d{1,2}(?:[.,]\d{1,2})?$/', $text)) {
            $minutes = (int) round((float) str_replace(',', '.', $text) * 60);
        } else {
            return null;
        }
        return $minutes > 0 && $minutes <= self::MAX_ENTRY_MINUTES ? $minutes : null;
    }

    /**
     * Minutes shown as hours: 7.5, 8, 7.25.
     *
     * @param int $minutes
     * @return string
     */
    public static function hours(int $minutes): string {
        $hours = rtrim(rtrim(format_float($minutes / 60, 2, true, false), '0'), '.,');
        return $hours === '' ? '0' : $hours;
    }

    /**
     * Days a supervisor's link keeps working.
     *
     * @return int
     */
    public static function link_days(): int {
        $days = (int) get_config('report_evidencereporter', 'placementlinkdays');
        return $days > 0 ? $days : self::LINK_DAYS;
    }

    /**
     * Make a new link for the supervisor. Any earlier link stops working. Only a hash of the token is kept, so the link
     * can be shown once (to copy) or emailed, never looked up again.
     *
     * @param stdClass $placement
     * @param string $how email or copied
     * @return moodle_url
     */
    public static function make_link(stdClass $placement, string $how): moodle_url {
        global $DB, $USER;
        $token = bin2hex(random_bytes(24));
        $now = time();
        $DB->update_record(self::TABLE, (object) [
            'id' => $placement->id,
            'tokenhash' => hash('sha256', $token),
            'tokenexpires' => $now + self::link_days() * DAYSECS,
            'tokensent' => $now,
            'tokenby' => (int) $USER->id,
            'tokenhow' => $how,
        ]);
        return new moodle_url('/report/evidencereporter/supervisor.php', ['t' => $token]);
    }

    /**
     * Stop the supervisor's link working.
     *
     * @param int $placementid
     */
    public static function revoke_link(int $placementid): void {
        global $DB;
        $DB->update_record(self::TABLE, (object) ['id' => $placementid, 'tokenhash' => null, 'tokenexpires' => 0]);
    }

    /**
     * Does the placement have a link that still works?
     *
     * @param stdClass $placement
     * @param int|null $now
     * @return bool
     */
    public static function link_active(stdClass $placement, ?int $now = null): bool {
        return !empty($placement->tokenhash) && (int) $placement->tokenexpires > ($now ?? time());
    }

    /**
     * The placement a supervisor's link is for, if the link is real and still works.
     *
     * @param string $token
     * @param int|null $now
     * @return stdClass|null
     */
    public static function from_token(string $token, ?int $now = null): ?stdClass {
        global $DB;
        if (!preg_match('/^[0-9a-f]{48}$/', $token)) {
            return null;
        }
        $placement = $DB->get_record(self::TABLE, ['tokenhash' => hash('sha256', $token)]);
        if (!$placement || !self::link_active($placement, $now)) {
            return null;
        }
        return $placement;
    }

    /**
     * Note that the supervisor opened their link.
     *
     * @param int $placementid
     */
    public static function opened(int $placementid): void {
        global $DB;
        $DB->set_field(self::TABLE, 'lastopened', time(), ['id' => $placementid]);
    }

    /**
     * Email the supervisor a new link (any earlier one stops working).
     *
     * @param stdClass $placement
     * @return bool Sent
     */
    public static function send_link(stdClass $placement): bool {
        global $DB;
        $url = self::make_link($placement, 'email');
        $placement = self::get((int) $placement->id);
        $learner = \core_user::get_user($placement->userid, '*', MUST_EXIST);
        $course = get_course($placement->courseid);
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
        $waiting = $DB->count_records(self::ENTRIES, ['placementid' => $placement->id, 'status' => self::WAITING]);

        $recipient = \core_user::get_noreply_user();
        $recipient = clone $recipient;
        $recipient->email = $placement->supervisoremail;
        $recipient->firstname = $placement->supervisorname;
        $recipient->lastname = '';
        $recipient->auth = 'manual';
        $recipient->mailformat = 1;
        $recipient->emailstop = 0;
        $recipient->deleted = 0;
        $recipient->suspended = 0;

        $values = [
            'learner' => fullname($learner),
            'workplace' => $placement->workplace,
            'course' => format_string($course->fullname, true, ['context' => context_course::instance($course->id)]),
            'linkdays' => self::link_days(),
        ];
        $built = email_templates::compose('supervisorlink', $values, [
            [$str('plclearner'), $values['learner']],
            [$str('plcworkplace'), $placement->workplace],
            [$str('plccourse'), $values['course']],
            [$str('plcwaitingcount'), (string) $waiting],
            [$str('emaill_plcopen'), $url],
            [$str('plclinkuntil'), dates::date((int) $placement->tokenexpires)],
        ], $recipient);
        return (bool) email_to_user($recipient, \core_user::get_noreply_user(), $built->subject, $built->text, $built->html);
    }

    /**
     * The supervisor signs: each waiting entry confirmed (with the hours they confirm) or queried (with a comment),
     * an optional report on the learner, their typed name and the declaration. Confirmed entries lock.
     *
     * @param stdClass $placement
     * @param array $decisions entryid => ['status' => CONFIRMED or QUERIED, 'minutes' => int, 'comment' => string]
     * @param string $signedname
     * @param string $comment Report on the learner
     * @param string $ip
     * @param string $useragent
     * @return int The sign-off's id
     */
    public static function sign(
        stdClass $placement,
        array $decisions,
        string $signedname,
        string $comment = '',
        string $ip = '',
        string $useragent = ''
    ): int {
        global $DB;
        $signedname = trim($signedname);
        $comment = trim($comment);
        if ($signedname === '') {
            throw new \invalid_parameter_exception('The supervisor\'s name is needed');
        }
        $entries = self::entries((int) $placement->id);
        $decided = [];
        foreach ($decisions as $entryid => $decision) {
            $entry = $entries[(int) $entryid] ?? null;
            if (!$entry || (int) $entry->status !== self::WAITING) {
                continue;
            }
            $status = (int) ($decision['status'] ?? 0);
            if (!in_array($status, [self::CONFIRMED, self::QUERIED], true)) {
                continue;
            }
            $minutes = $status === self::CONFIRMED ? (int) ($decision['minutes'] ?? $entry->minutes) : 0;
            if ($status === self::CONFIRMED) {
                self::check_minutes($minutes);
            }
            $entrycomment = trim((string) ($decision['comment'] ?? ''));
            if ($status === self::QUERIED && $entrycomment === '') {
                throw new \invalid_parameter_exception('A query needs a comment');
            }
            $decided[(int) $entryid] = (object) ['status' => $status, 'minutes' => $minutes, 'comment' => $entrycomment];
        }
        if (!$decided && $comment === '') {
            throw new \invalid_parameter_exception('Nothing to sign');
        }

        $now = time();
        $transaction = $DB->start_delegated_transaction();
        $signoffid = (int) $DB->insert_record(self::SIGNOFFS, (object) [
            'placementid' => $placement->id,
            'signedname' => \core_text::substr($signedname, 0, 255),
            'supervisoremail' => $placement->supervisoremail,
            'comment' => $comment,
            'confirmedminutes' => array_sum(array_map(fn($d) => $d->minutes, $decided)),
            'entries' => count($decided),
            'ip' => \core_text::substr($ip, 0, 45),
            'useragent' => \core_text::substr($useragent, 0, 255),
            'timesigned' => $now,
        ]);
        foreach ($decided as $entryid => $decision) {
            $DB->update_record(self::ENTRIES, (object) [
                'id' => $entryid,
                'status' => $decision->status,
                'confirmedminutes' => $decision->minutes,
                'supervisorcomment' => $decision->comment,
                'signoffid' => $signoffid,
                'timemodified' => $now,
            ]);
        }
        $signoff = $DB->get_record(self::SIGNOFFS, ['id' => $signoffid]);
        $DB->set_field(self::SIGNOFFS, 'signhash', self::fingerprint($placement, $signoff), ['id' => $signoffid]);
        $transaction->allow_commit();
        return $signoffid;
    }

    /**
     * SHA-256 of a sign-off: the placement (learner, workplace, supervisor), every entry it decided (date, hours logged,
     * activities, decision, hours confirmed, comment), the name typed, the report and the time.
     *
     * @param stdClass $placement
     * @param stdClass $signoff
     * @return string
     */
    public static function fingerprint(stdClass $placement, stdClass $signoff): string {
        global $DB;
        $entries = $DB->get_records(self::ENTRIES, ['signoffid' => $signoff->id], 'id');
        $data = [
            'placement' => (int) $placement->id,
            'learner' => (int) $placement->userid,
            'workplace' => (string) $placement->workplace,
            'supervisor' => (string) $signoff->supervisoremail,
            'signedname' => (string) $signoff->signedname,
            'comment' => (string) $signoff->comment,
            'time' => (int) $signoff->timesigned,
            'entries' => array_values(array_map(fn($e) => [
                (int) $e->id, (int) $e->entrydate, (int) $e->minutes, (string) $e->activities, (int) $e->status,
                (int) $e->confirmedminutes, (string) $e->supervisorcomment,
            ], $entries)),
        ];
        return hash('sha256', json_encode($data));
    }

    /**
     * Does a sign-off still match its fingerprint?
     *
     * @param stdClass $placement
     * @param stdClass $signoff
     * @return bool
     */
    public static function signoff_intact(stdClass $placement, stdClass $signoff): bool {
        return !empty($signoff->signhash) && hash_equals((string) $signoff->signhash, self::fingerprint($placement, $signoff));
    }

    /**
     * An assessor records that they verified the supervisor and the hours (for example, a phone call).
     *
     * @param int $placementid
     * @param string $note How
     */
    public static function verify(int $placementid, string $note): void {
        global $DB, $USER;
        $DB->update_record(self::TABLE, (object) [
            'id' => $placementid,
            'verifiedby' => (int) $USER->id,
            'timeverified' => time(),
            'verifynote' => trim($note),
        ]);
    }

    /**
     * A placement's record as HTML, for evidence packs: details, totals, every entry and every sign-off.
     *
     * @param stdClass $placement
     * @param identity|null $identity Names to show or hide
     * @return string
     */
    public static function record_html(stdClass $placement, ?identity $identity = null): string {
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
        $staff = function (int $userid) use ($identity): string {
            $user = $userid ? \core_user::get_user($userid) : null;
            if (!$user) {
                return '';
            }
            return $identity ? $identity->staff(fullname($user)) : fullname($user);
        };
        $learner = \core_user::get_user($placement->userid);
        $learnername = $learner ? ($identity ? $identity->name() : fullname($learner)) : '';
        // The supervisor's name and email are hidden with staff names; free text loses the learner's names.
        $supervisor = fn(string $name) => $identity ? $identity->staff($name) : $name;
        $hideemail = $identity && $identity->staff('x') !== 'x';
        $text = fn(string $t) => $identity ? $identity->text($t) : $t;
        $entries = self::entries((int) $placement->id);
        $totals = self::totals($placement, $entries);
        $row = fn(string $label, string $value) => '<tr><th width="30%">' . s($label) . '</th><td>' . $value . '</td></tr>';
        $html = '<h2>' . s($str('plcrecord') . ': ' . $placement->workplace) . '</h2>'
            . '<table border="1" cellpadding="4" width="100%">'
            . $row($str('plclearner'), s($learnername))
            . $row($str('plcworkplace'), s($placement->workplace))
            . $row($str('plcsupervisor'), s(trim($supervisor((string) $placement->supervisorname)
                . ($placement->supervisorrole ? ', ' . $placement->supervisorrole : ''))))
            . $row($str('plcdates'), s(self::dates_text($placement)))
            . $row($str('plchoursrequired'), s($totals->required ? self::hours($totals->required) : '-'))
            . $row($str('plchoursconfirmed'), s(self::hours($totals->confirmed)
                . ($totals->percent !== null ? ' (' . $totals->percent . '%)' : '')))
            . $row($str('plchourswaiting'), s(self::hours($totals->waiting)))
            . $row($str('plcverified'), s($placement->timeverified
                ? dates::date((int) $placement->timeverified) . ', ' . $staff((int) $placement->verifiedby)
                    . ((string) $placement->verifynote !== '' ? ': ' . $text((string) $placement->verifynote) : '')
                : $str('plcnotverified')))
            . '</table>';

        $html .= '<h3>' . s($str('plcentries')) . '</h3>';
        if (!$entries) {
            $html .= '<p>' . s($str('plcnoentries')) . '</p>';
        } else {
            $html .= '<table border="1" cellpadding="4" width="100%"><tr><th>' . s(get_string('date')) . '</th><th>'
                . s($str('plchours')) . '</th><th>' . s($str('plcactivities')) . '</th><th>' . s(get_string('status'))
                . '</th><th>' . s($str('plcsupervisorcomment')) . '</th></tr>';
            foreach ($entries as $entry) {
                $html .= '<tr><td>' . s(dates::date((int) $entry->entrydate)) . '</td><td>' . s(self::entry_hours($entry))
                    . '</td><td>' . nl2br(s($text((string) $entry->activities))) . '</td><td>' . s(self::status_text($entry))
                    . '</td><td>' . nl2br(s($text((string) $entry->supervisorcomment))) . '</td></tr>';
            }
            $html .= '</table>';
        }

        $signoffs = self::signoffs((int) $placement->id);
        $html .= '<h3>' . s($str('plcsignoffs')) . '</h3>';
        if (!$signoffs) {
            $html .= '<p>' . s($str('plcnosignoffs')) . '</p>';
        }
        foreach ($signoffs as $signoff) {
            $html .= '<table border="1" cellpadding="4" width="100%">'
                . $row($str('plcsignedby'), s($supervisor((string) $signoff->signedname)
                    . ($hideemail ? '' : ' <' . $signoff->supervisoremail . '>')))
                . $row($str('plcsignedon'), s(dates::datetime((int) $signoff->timesigned, 'strftimedaydatetime')))
                . $row($str('plcsignedentries'), s($str('plcsignedsummary', (object) ['entries' => $signoff->entries,
                    'hours' => self::hours((int) $signoff->confirmedminutes)])))
                . ((string) $signoff->comment !== ''
                    ? $row($str('plcreport'), nl2br(s($text((string) $signoff->comment)))) : '')
                . $row($str('plcdeclaration'), s($str('plcdeclarationtext')))
                . $row($str('plcfrom'), s(trim($signoff->ip . ' ' . $signoff->useragent)))
                . $row($str('plcfingerprint'), s($signoff->signhash . ' ('
                    . $str(self::signoff_intact($placement, $signoff) ? 'plcintact' : 'plcchanged') . ')'))
                . '</table><br>';
        }
        return $html;
    }

    /**
     * Start and end dates as text.
     *
     * @param stdClass $placement
     * @return string
     */
    public static function dates_text(stdClass $placement): string {
        $start = (int) $placement->startdate ? dates::date((int) $placement->startdate) : '';
        $end = (int) $placement->enddate ? dates::date((int) $placement->enddate) : '';
        return trim($start . ($end !== '' ? ' – ' . $end : ''), ' –') ?: '-';
    }

    /**
     * An entry's hours: as logged, and as confirmed when the supervisor changed them.
     *
     * @param stdClass $entry
     * @return string
     */
    public static function entry_hours(stdClass $entry): string {
        $text = self::hours((int) $entry->minutes);
        if ((int) $entry->status === self::CONFIRMED && (int) $entry->confirmedminutes !== (int) $entry->minutes) {
            $text .= ' → ' . self::hours((int) $entry->confirmedminutes);
        }
        return $text;
    }

    /**
     * An entry's status in words.
     *
     * @param stdClass $entry
     * @return string
     */
    public static function status_text(stdClass $entry): string {
        $keys = [self::WAITING => 'plcwaiting', self::CONFIRMED => 'plcconfirmed', self::QUERIED => 'plcqueried'];
        return get_string($keys[(int) $entry->status] ?? 'plcwaiting', 'report_evidencereporter');
    }

    /**
     * Throw for hours out of range.
     *
     * @param int $minutes
     */
    private static function check_minutes(int $minutes): void {
        if ($minutes <= 0 || $minutes > self::MAX_ENTRY_MINUTES) {
            throw new \invalid_parameter_exception('Hours out of range');
        }
    }
}
