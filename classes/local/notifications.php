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

use cm_info;
use moodle_url;
use stdClass;

/**
 * Emails (and Moodle notifications) for the assessment process: whose turn it is next, and assessment tools that
 * change after their pre-use review.
 *
 * Two kinds: "your turn" messages and tool changes go straight away; reminders (marking, sign-off, results for the SMS,
 * the validation schedule and actions coming due) go in one daily summary per person. Every message is logged, so
 * nothing is sent twice for the same state, and anything still overdue is mentioned again once a week.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notifications {
    /** @var string Log of what was sent. */
    public const LOG = 'report_evidencereporter_nlog';

    /** @var int Days before something still overdue is mentioned again. */
    public const REPEAT_DAYS = 7;

    /** @var int Days ahead an action due is mentioned. */
    public const DUE_DAYS = 7;

    /** @var int Days ahead a course's start makes its unreviewed tools worth mentioning. */
    public const STARTING_DAYS = 30;

    /**
     * Send one of Evidence Reporter's emails ({@see email_templates}): the wording the site uses, then the locked details
     * and links.
     *
     * @param string $provider Message provider
     * @param string $email One of {@see email_templates::EMAILS}
     * @param int $userid
     * @param array $values Placeholder values (plain text)
     * @param array $locked Details and links (see {@see email_templates::compose()})
     * @param moodle_url|null $url The main link, for the notification
     * @param string $urlname
     * @param stdClass|null $from Who it's from (default the no-reply user)
     * @param int $courseid The course it's about, if any
     * @return bool Sent
     */
    public static function send_email(
        string $provider,
        string $email,
        int $userid,
        array $values,
        array $locked,
        ?moodle_url $url = null,
        string $urlname = '',
        ?stdClass $from = null,
        int $courseid = 0
    ): bool {
        $user = \core_user::get_user($userid);
        if (!$user || $user->deleted || $user->suspended || \core_user::is_real_user($userid) === false) {
            return false;
        }
        $built = email_templates::compose($email, $values, $locked, $user);
        $message = new \core\message\message();
        $message->component = 'report_evidencereporter';
        $message->name = $provider;
        $message->userfrom = $from ?? \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = $built->subject;
        $message->fullmessage = $built->text;
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = $built->html;
        $message->smallmessage = $built->subject;
        $message->notification = 1;
        if ($courseid) {
            $message->courseid = $courseid;
        }
        if ($url) {
            $message->contexturl = $url->out(false);
            $message->contexturlname = $urlname !== '' ? $urlname : $built->subject;
        }
        return (bool) message_send($message);
    }

    /**
     * Has this been sent to the user for this state (or, with a repeat, within that many days)?
     *
     * @param string $kind
     * @param string $itemkey
     * @param int $userid
     * @param string $state
     * @param int $repeatdays 0 to send once per state; otherwise send again after this many days
     * @param int|null $now
     * @return bool
     */
    public static function sent(
        string $kind,
        string $itemkey,
        int $userid,
        string $state,
        int $repeatdays = 0,
        ?int $now = null
    ): bool {
        global $DB;
        $last = $DB->get_field_sql(
            "SELECT MAX(timesent) FROM {" . self::LOG . "}
              WHERE kind = :kind AND itemkey = :itemkey AND userid = :userid AND state = :state",
            ['kind' => $kind, 'itemkey' => $itemkey, 'userid' => $userid, 'state' => $state]
        );
        if (!$last) {
            return false;
        }
        return !$repeatdays || (int) $last > ($now ?? time()) - $repeatdays * DAYSECS + HOURSECS;
    }

    /**
     * Note that something was sent.
     *
     * @param string $kind
     * @param string $itemkey
     * @param int $userid
     * @param string $state
     * @param int|null $now
     */
    public static function log(string $kind, string $itemkey, int $userid, string $state, ?int $now = null): void {
        global $DB;
        $DB->insert_record(self::LOG, (object) ['kind' => $kind, 'itemkey' => $itemkey, 'userid' => $userid,
            'state' => \core_text::substr($state, 0, 100), 'timesent' => $now ?? time()]);
    }

    /**
     * People who keep the validation log (compliance managers).
     *
     * @return int[]
     */
    public static function compliance_managers(): array {
        return self::active(array_keys(get_users_by_capability(
            \context_system::instance(),
            validation::CAPABILITY,
            'u.id'
        )));
    }

    /**
     * People who build the course (editing teachers): enrolled, active and able to manage activities.
     *
     * @param int $courseid
     * @return int[]
     */
    public static function course_builders(int $courseid): array {
        $users = get_enrolled_users(
            \context_course::instance($courseid),
            'moodle/course:manageactivities',
            0,
            'u.id',
            null,
            0,
            0,
            true
        );
        return self::active(array_keys($users));
    }

    /**
     * Validators with an account on a validation.
     *
     * @param int $validationid
     * @return int[]
     */
    public static function reviewers(int $validationid): array {
        $ids = array_map(fn($v) => (int) $v->userid, validation::get_validators($validationid));
        return self::active(array_values(array_filter($ids)));
    }

    /**
     * Only real, active users, once each.
     *
     * @param int[] $userids
     * @return int[]
     */
    private static function active(array $userids): array {
        global $DB;
        $userids = array_values(array_unique(array_map('intval', array_filter($userids))));
        if (!$userids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($userids);
        return array_map('intval', $DB->get_fieldset_select('user', 'id', "id $in AND deleted = 0 AND suspended = 0", $params));
    }

    /**
     * The activity's name with its course, for messages.
     *
     * @param cm_info $cm
     * @return array name, course
     */
    private static function tool_words(cm_info $cm): array {
        return [
            'name' => $cm->get_formatted_name(),
            'course' => format_string($cm->get_course()->fullname, true, ['context' => \context_course::instance($cm->course)]),
        ];
    }

    /**
     * The tool's locked detail line and link.
     *
     * @param cm_info $cm
     * @param string $version
     * @return array [tool line, open-the-tool link]
     */
    private static function tool_lines(cm_info $cm, string $version): array {
        $words = self::tool_words($cm);
        return [
            [
                self::str('emaill_tool'),
                $words['name'] . ($version !== '-' ? ' (' . self::str('emaill_version', $version) . ')' : '') . ', '
                    . $words['course'],
            ],
            [self::str('emaill_opentool'), $cm->url ?? new moodle_url('/course/view.php', ['id' => $cm->course])],
        ];
    }

    /**
     * A language string.
     *
     * @param string $key
     * @param mixed $a
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return terms::str($key, $a);
    }

    // Your turn.

    /**
     * A course builder says a tool is ready for its pre-use review: compliance managers are told.
     *
     * @param cm_info $cm
     * @return int People told
     */
    public static function review_requested(cm_info $cm): int {
        global $DB, $USER;
        $details = tool_details::get((int) $cm->id);
        $DB->set_field(tool_details::TABLE, 'reviewrequested', time(), ['cmid' => $cm->id]);
        $DB->set_field(tool_details::TABLE, 'reviewrequestedby', (int) $USER->id, ['cmid' => $cm->id]);
        $links = review_sheet::links($cm);
        $version = trim((string) $details->toolversion) ?: '-';
        $values = self::tool_words($cm) + ['version' => $version, 'by' => fullname($USER)];
        $url = new moodle_url('/report/evidencereporter/validation.php', ['courseid' => $cm->course]);
        $url->set_anchor('preuse');
        $locked = self::tool_lines($cm, $version);
        $locked[] = [self::str('emaill_sheet'), $links['sheet']];
        if ($links['guide']) {
            $locked[] = [self::str('emaill_guide'), $links['guide']];
        }
        $locked[] = [self::str('emaill_mapping'), $links['mapping']];
        $locked[] = [self::str('emaill_startreview'), $url];
        $count = 0;
        foreach (self::compliance_managers() as $userid) {
            $count += (int) self::send_email(
                'handoff',
                'reviewrequested',
                $userid,
                $values,
                $locked,
                $url,
                self::str('preusenew')
            );
        }
        return $count;
    }

    /**
     * A pre-use review was finalised: whoever asked for it and the course's builders are told the outcome; anyone given an
     * action is told.
     *
     * @param stdClass $validation The finalised validation
     */
    public static function validation_finalised(stdClass $validation): void {
        global $DB, $USER;
        if (validation::is_preuse($validation) && ($cm = validation::get_tool($validation))) {
            $details = tool_details::get((int) $cm->id);
            $changes = array_filter(validation::get_checks((int) $validation->id), fn($c) => $c->response === 'no');
            $outcome = $changes ? 'changes' : 'approved';
            $version = trim((string) $validation->toolversion) ?: '-';
            $checks = implode(', ', array_map(fn($c) => self::str('preusecheck_' . $c->checkname), $changes));
            $values = self::tool_words($cm) + ['version' => $version, 'by' => fullname($USER), 'checks' => $checks];
            $reviewurl = new moodle_url('/report/evidencereporter/validation.php', ['id' => $validation->id]);
            [$toolline, $toollink] = self::tool_lines($cm, $version);
            $locked = [$toolline, $changes ? [self::str('emaill_notmet'), $checks]
                : [self::str('emaill_outcome'), self::str('emaill_approved')], [self::str('emaill_openreview'), $reviewurl],
                $toollink];
            $recipients = array_merge(
                $details->reviewrequestedby ? [(int) $details->reviewrequestedby] : [],
                self::course_builders((int) $cm->course)
            );
            foreach (self::active($recipients) as $userid) {
                if ($userid === (int) $USER->id) {
                    continue;
                }
                self::send_email(
                    'handoff',
                    'review' . $outcome,
                    $userid,
                    $values,
                    $locked,
                    $reviewurl,
                    format_string($validation->name)
                );
            }
            if (tool_details::exists((int) $cm->id)) {
                $DB->set_field(tool_details::TABLE, 'reviewrequested', 0, ['cmid' => $cm->id]);
            }
        }
        foreach (validation::get_findings((int) $validation->id) as $finding) {
            if ($finding->type === 'improvement' && $finding->ownerid) {
                self::action_assigned(
                    'v' . $finding->id,
                    (int) $finding->ownerid,
                    (string) $finding->action,
                    (int) $finding->duedate,
                    format_string($validation->name)
                );
            }
        }
    }

    /**
     * Someone on this site was named as a validator: asked to do it, or, when there's nothing left to answer, to confirm.
     *
     * @param int $validationid
     * @param int $userid
     * @return bool Told
     */
    public static function validator_added(int $validationid, int $userid): bool {
        $ready = !validation::unanswered(validation::get($validationid));
        return self::tell_validator($ready ? 'validationconfirm' : 'validationasked', $validationid, $userid);
    }

    /**
     * Answers were saved: once every check or judgement has one, the validators on this site who haven't confirmed are
     * asked to, once each. Whoever saved the last answer isn't: they're on the page with the button.
     *
     * @param int $validationid
     * @return int Told
     */
    public static function ready_to_confirm(int $validationid): int {
        global $USER;
        $validation = validation::get($validationid);
        if (validation::is_final($validation) || validation::unanswered($validation)) {
            return 0;
        }
        $told = 0;
        $reviewed = validation::reviewed_hash($validation);
        foreach (validation::get_validators($validationid) as $validator) {
            $userid = (int) $validator->userid;
            if (
                $userid && $userid !== (int) $USER->id
                    && validation::confirmation_state($validator, $reviewed) !== validation::CONFIRM_DONE
                    && !self::sent('validationconfirm', 'val:' . $validationid, $userid, 'ready')
            ) {
                $told += (int) self::tell_validator('validationconfirm', $validationid, $userid);
            }
        }
        return $told;
    }

    /**
     * Send a validator an email about their validation.
     *
     * @param string $email validationasked or validationconfirm
     * @param int $validationid
     * @param int $userid
     * @return bool Told
     */
    private static function tell_validator(string $email, int $validationid, int $userid): bool {
        $name = format_string(validation::get($validationid)->name);
        $url = new moodle_url('/report/evidencereporter/myvalidations.php', ['id' => $validationid]);
        $sent = self::send_email('validationconfirm', $email, $userid, ['name' => $name], [
            [self::str('emaill_record'), $name],
            [self::str('emaill_openrecord'), $url],
        ], $url, terms::str('myvalidations'));
        if ($sent && $email === 'validationconfirm') {
            self::log('validationconfirm', 'val:' . $validationid, $userid, 'ready');
        }
        return $sent;
    }

    /**
     * A validator confirmed: when every validator has, whoever is recording the validation is told it can be finalised.
     *
     * @param int $validationid
     * @return bool Told
     */
    public static function validator_confirmed(int $validationid): bool {
        global $USER;
        $validation = validation::get($validationid);
        if (validation::unanswered($validation)) {
            return false;
        }
        $reviewed = validation::reviewed_hash($validation);
        foreach (validation::get_validators($validationid) as $validator) {
            if (!$validator->declared || validation::confirmation_state($validator, $reviewed) !== validation::CONFIRM_DONE) {
                return false;
            }
        }
        $recorder = (int) $validation->createdby;
        if (
            !$recorder || $recorder === (int) $USER->id
                || self::sent('allconfirmed', 'val:' . $validationid, $recorder, $reviewed)
        ) {
            return false;
        }
        $name = format_string($validation->name);
        $url = new moodle_url('/report/evidencereporter/validation.php', ['id' => $validationid]);
        $sent = self::send_email(
            'handoff',
            'allconfirmed',
            $recorder,
            ['name' => $name],
            array_merge(
                [[self::str('emaill_record'), $name]],
                validation::not_independent($validation) ? [[self::str('validationnotindependent_short'),
                    self::str('validationnotindependent_desc')]] : [],
                [[self::str('emaill_openrecord'), $url]]
            ),
            $url,
            $name
        );
        if ($sent) {
            self::log('allconfirmed', 'val:' . $validationid, $recorder, $reviewed);
        }
        return $sent;
    }

    /**
     * Someone was made responsible for an action (from a validation, a pre-use review or the improvement register).
     *
     * @param string $key v plus a validation finding ID, or c plus a register ID (as the register's keys)
     * @param int $ownerid
     * @param string $action
     * @param int $duedate
     * @param string $from Where it came from, e.g. the validation's name
     * @return bool Told
     */
    public static function action_assigned(string $key, int $ownerid, string $action, int $duedate, string $from): bool {
        global $USER;
        if (!$ownerid || $ownerid === (int) $USER->id || self::sent('actionassigned', $key, $ownerid, 'assigned')) {
            return false;
        }
        $due = $duedate ? dates::date($duedate) : self::str('ntf_nodue');
        $url = new moodle_url('/report/evidencereporter/improvements.php');
        $sent = self::send_email('handoff', 'actionassigned', $ownerid, ['from' => $from, 'due' => $due], [
            [self::str('emaill_action'), shorten_text(trim($action), 400)],
            [self::str('emaill_from'), $from],
            [self::str('emaill_due'), $due],
            [self::str('emaill_openregister'), $url],
        ], $url, self::str('ciregister'));
        if ($sent) {
            self::log('actionassigned', $key, $ownerid, 'assigned');
        }
        return $sent;
    }

    /**
     * Tell people once that a reviewed tool changed since its review (without a new version).
     *
     * @param cm_info $cm The tool now (for a carried review, the copy)
     * @param stdClass $review Its latest finalised pre-use review
     * @param int[] $managers
     * @param int $now
     * @return int Sent
     */
    private static function tool_changed(cm_info $cm, stdClass $review, array $managers, int $now): int {
        $parts = tool_fingerprint::changed($cm, json_decode((string) $review->toolhashes, true) ?: []);
        if (!$parts) {
            return 0;
        }
        $sent = 0;
        $state = substr(hash('sha256', json_encode(tool_fingerprint::parts($cm))), 0, 40);
        $saved = in_array('gradingform', $parts, true) ? tool_fingerprint::gradingform_saved($cm) : null;
        $who = $saved && $saved->userid && ($u = \core_user::get_user($saved->userid)) ? fullname($u) : '';
        $values = self::tool_words($cm) + ['reviewed' => dates::date((int) $review->timefinalised)];
        $reviewurl = new moodle_url('/report/evidencereporter/validation.php', ['id' => $review->id]);
        [$toolline, $toollink] = self::tool_lines($cm, trim((string) $review->toolversion) ?: '-');
        $locked = [$toolline, [self::str('emaill_changed'), tool_fingerprint::describe($parts) . ($who !== ''
            ? '. ' . self::str('ntf_savedby', ['name' => $who,
                'date' => dates::datetime($saved->time, 'strftimedatetimeshort')]) : '')],
            [self::str('emaill_reviewedon'), $values['reviewed']], [self::str('emaill_openreview'), $reviewurl], $toollink];
        $recipients = self::active(array_merge(
            $managers,
            self::reviewers((int) $review->id),
            self::course_builders((int) $cm->course)
        ));
        foreach ($recipients as $userid) {
            if (self::sent('toolchanged', 'cm:' . $cm->id, $userid, $state)) {
                continue;
            }
            if (
                self::send_email(
                    'toolchanged',
                    'toolchanged',
                    $userid,
                    $values,
                    $locked,
                    $reviewurl,
                    format_string($review->name)
                )
            ) {
                self::log('toolchanged', 'cm:' . $cm->id, $userid, $state, $now);
                $sent++;
            }
        }
        return $sent;
    }

    // Appeals.

    /**
     * An appeal was lodged: tell the compliance managers and whoever manages appeals in the course (not whoever lodged
     * it, nor the assessor whose decision it is, who hears from the reviewer).
     *
     * @param stdClass $appeal
     * @return int Sent
     */
    public static function appeal_lodged(stdClass $appeal): int {
        global $USER;
        $context = \context_course::instance($appeal->courseid);
        $managers = array_keys(get_enrolled_users($context, 'report/evidencereporter:appeals', 0, 'u.id', null, 0, 0, true));
        $userids = self::active(array_merge(self::compliance_managers(), $managers));
        $userids = array_diff($userids, [(int) $USER->id, (int) $appeal->assessorid, (int) $appeal->userid]);
        [$values, $locked, $url] = self::appeal_words($appeal);
        $courseid = (int) $appeal->courseid;
        $sent = 0;
        foreach ($userids as $userid) {
            $sent += (int) self::send_email('handoff', 'appeallodged', (int) $userid, $values, $locked, $url, '', null, $courseid);
        }
        return $sent;
    }

    /**
     * A reviewer was assigned: tell them.
     *
     * @param stdClass $appeal
     * @return bool
     */
    public static function appeal_assigned(stdClass $appeal): bool {
        global $USER;
        if (!$appeal->reviewerid || (int) $appeal->reviewerid === (int) $USER->id) {
            return false;
        }
        [$values, $locked, $url] = self::appeal_words($appeal);
        $courseid = (int) $appeal->courseid;
        $reviewerid = (int) $appeal->reviewerid;
        return self::send_email('handoff', 'appealassigned', $reviewerid, $values, $locked, $url, '', null, $courseid);
    }

    /**
     * The outcome was recorded: tell the learner.
     *
     * @param stdClass $appeal
     * @return bool
     */
    public static function appeal_decided(stdClass $appeal): bool {
        [$values, , $url] = self::appeal_words($appeal);
        $values['outcome'] = appeals::status_text($appeal);
        $locked = [[self::str('appealoutcome'), shorten_text((string) $appeal->outcome, 1000)]];
        if ((string) $appeal->nextsteps !== '') {
            $locked[] = [self::str('appealnextsteps'), shorten_text((string) $appeal->nextsteps, 1000)];
        }
        $locked[] = [self::str('emaill_openappeal'), $url];
        $courseid = (int) $appeal->courseid;
        return self::send_email('handoff', 'appealdecided', (int) $appeal->userid, $values, $locked, $url, '', null, $courseid);
    }

    /**
     * An appeal's placeholder values, details and link.
     *
     * @param stdClass $appeal
     * @return array [values, locked lines, url]
     */
    private static function appeal_words(stdClass $appeal): array {
        $learner = \core_user::get_user($appeal->userid);
        $assessor = $appeal->assessorid ? \core_user::get_user($appeal->assessorid) : null;
        $course = get_course($appeal->courseid);
        $url = new moodle_url('/report/evidencereporter/appeals.php', ['id' => $appeal->id]);
        $values = [
            'learner' => $learner ? fullname($learner) : '',
            'name' => appeals::subject($appeal),
            'course' => format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]),
            'due' => dates::date((int) $appeal->duedate),
        ];
        $decision = trim($appeal->decision . ($assessor ? ', ' . fullname($assessor) : '')
            . ($appeal->timedecision ? ', ' . dates::date((int) $appeal->timedecision) : ''), ', ');
        $locked = [
            [self::str('appealdecision'), $decision !== '' ? $decision : '-'],
            [self::str('appealgrounds'), shorten_text((string) $appeal->grounds, 1000)],
            [self::str('appealdue'), $values['due']],
            [self::str('emaill_openappeal'), $url],
        ];
        return [$values, $locked, $url];
    }

    // Tool changes.

    /**
     * Look for tools changed since their pre-use review, and assessments added to running courses with no review, and
     * tell the compliance managers, the reviewers and the course's builders (once for each change).
     *
     * @param int|null $now
     * @return int Messages sent
     */
    public static function watch_tools(?int $now = null): int {
        global $DB;
        $now = $now ?? time();
        $sent = 0;
        $managers = self::compliance_managers();

        // The latest finalised pre-use review of each tool that has fingerprints.
        $reviews = $DB->get_records_sql(
            "SELECT v.*
               FROM {" . validation::TABLE . "} v
               JOIN (SELECT cmid, MAX(timefinalised) AS latest
                       FROM {" . validation::TABLE . "}
                      WHERE type = :pre AND status = :final
                   GROUP BY cmid) l ON l.cmid = v.cmid AND l.latest = v.timefinalised
              WHERE v.type = :pre2 AND v.status = :final2 AND v.toolhashes IS NOT NULL",
            ['pre' => validation::TYPE_PRE, 'final' => validation::FINAL, 'pre2' => validation::TYPE_PRE,
                'final2' => validation::FINAL]
        );
        foreach ($reviews as $review) {
            $cm = validation::get_tool($review);
            if ($cm) {
                $sent += self::tool_changed($cm, $review, $managers, $now);
            }
        }
        // Copies restored at rollover carrying another activity's review: checked against the copy itself.
        foreach (rollover::carrying() as $origin) {
            $review = validation::latest_preuse((int) $origin->cmid);
            if (!$review || empty($review->toolhashes)) {
                continue;
            }
            $course = $DB->get_field('course_modules', 'course', ['id' => $origin->cmid]);
            try {
                $cm = $course ? get_fast_modinfo((int) $course)->get_cm((int) $origin->cmid) : null;
            } catch (\moodle_exception $e) {
                $cm = null;
            }
            if ($cm) {
                $sent += self::tool_changed($cm, $review, $managers, $now);
            }
        }

        // Assessments added to a course already running, with no pre-use review.
        $from = (int) get_config('report_evidencereporter', 'watchfrom');
        $modnames = tool_details::get_modnames();
        if ($modnames) {
            [$in, $params] = $DB->get_in_or_equal($modnames, SQL_PARAMS_NAMED);
            $params += ['now' => $now, 'from' => $from, 'pre' => validation::TYPE_PRE, 'final' => validation::FINAL];
            $cms = $DB->get_records_sql(
                "SELECT DISTINCT cm.id, cm.course
                   FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module
                   JOIN {course} c ON c.id = cm.course
                   JOIN {competency_modulecomp} mc ON mc.cmid = cm.id
                  WHERE m.name $in AND cm.deletioninprogress = 0
                        AND c.startdate > 0 AND c.startdate <= :now AND cm.added > c.startdate AND cm.added >= :from
                        AND NOT EXISTS (SELECT 1 FROM {" . validation::TABLE . "} v
                                         WHERE v.cmid = cm.id AND v.type = :pre AND v.status = :final)",
                $params
            );
            foreach ($cms as $record) {
                if (validation::latest_preuse((int) $record->id)) {
                    // Carries the review of the activity it was copied from.
                    continue;
                }
                try {
                    $cm = get_fast_modinfo((int) $record->course)->get_cm((int) $record->id);
                } catch (\moodle_exception $e) {
                    continue;
                }
                $values = self::tool_words($cm);
                $url = new moodle_url('/report/evidencereporter/validation.php', ['courseid' => $cm->course]);
                $url->set_anchor('preuse');
                $details = tool_details::get((int) $cm->id);
                $locked = self::tool_lines($cm, trim((string) $details->toolversion) ?: '-');
                $locked[] = [self::str('emaill_startreview'), $url];
                foreach (self::active(array_merge($managers, self::course_builders((int) $cm->course))) as $userid) {
                    if (self::sent('unreviewed', 'cm:' . $cm->id, $userid, 'new')) {
                        continue;
                    }
                    if (
                        self::send_email(
                            'toolchanged',
                            'unreviewed',
                            $userid,
                            $values,
                            $locked,
                            $url,
                            self::str('preusenew')
                        )
                    ) {
                        self::log('unreviewed', 'cm:' . $cm->id, $userid, 'new', $now);
                        $sent++;
                    }
                }
            }
        }
        return $sent;
    }
}
