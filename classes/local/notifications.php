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
     * Send a message from the no-reply user.
     *
     * @param string $provider handoff, toolchanged or dailysummary
     * @param int $userid
     * @param string $subject
     * @param string $body Plain text
     * @param moodle_url|null $url
     * @param string $urlname
     * @return bool Sent
     */
    public static function send(
        string $provider,
        int $userid,
        string $subject,
        string $body,
        ?moodle_url $url = null,
        string $urlname = ''
    ): bool {
        $user = \core_user::get_user($userid);
        if (!$user || $user->deleted || $user->suspended || \core_user::is_real_user($userid) === false) {
            return false;
        }
        $message = new \core\message\message();
        $message->component = 'report_evidencereporter';
        $message->name = $provider;
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = $subject;
        $message->fullmessage = $body . ($url ? "\n\n" . $url->out(false) : '');
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = '';
        $message->smallmessage = $subject;
        $message->notification = 1;
        if ($url) {
            $message->contexturl = $url->out(false);
            $message->contexturlname = $urlname !== '' ? $urlname : $subject;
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
     * @return array name, course, url
     */
    private static function tool_words(cm_info $cm): array {
        return [
            'name' => $cm->get_formatted_name(),
            'course' => format_string($cm->get_course()->fullname, true, ['context' => \context_course::instance($cm->course)]),
            'url' => ($cm->url ?? new moodle_url('/course/view.php', ['id' => $cm->course]))->out(false),
        ];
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
        $a = (object) (self::tool_words($cm) + ['version' => trim((string) $details->toolversion) ?: '-',
            'by' => fullname($USER), 'sheet' => $links['sheet']->out(false),
            'guide' => $links['guide'] ? $links['guide']->out(false)
                : get_string('ntf_noguide', 'report_evidencereporter'),
            'mapping' => $links['mapping']->out(false)]);
        $url = new moodle_url('/report/evidencereporter/validation.php', ['courseid' => $cm->course]);
        $url->set_anchor('preuse');
        $count = 0;
        foreach (self::compliance_managers() as $userid) {
            $count += (int) self::send(
                'handoff',
                $userid,
                get_string('ntf_reviewrequested_subject', 'report_evidencereporter', $a),
                get_string('ntf_reviewrequested_body', 'report_evidencereporter', $a),
                $url,
                get_string('preusenew', 'report_evidencereporter')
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
            $a = (object) (self::tool_words($cm) + ['version' => trim((string) $validation->toolversion) ?: '-',
                'by' => fullname($USER), 'checks' => implode(', ', array_map(
                    fn($c) => get_string('preusecheck_' . $c->checkname, 'report_evidencereporter'),
                    $changes
                ))]);
            $recipients = array_merge(
                $details->reviewrequestedby ? [(int) $details->reviewrequestedby] : [],
                self::course_builders((int) $cm->course)
            );
            foreach (self::active($recipients) as $userid) {
                if ($userid === (int) $USER->id) {
                    continue;
                }
                self::send(
                    'handoff',
                    $userid,
                    get_string('ntf_review' . $outcome . '_subject', 'report_evidencereporter', $a),
                    get_string('ntf_review' . $outcome . '_body', 'report_evidencereporter', $a),
                    new moodle_url('/report/evidencereporter/validation.php', ['id' => $validation->id]),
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
     * A validator confirmed: when every validator has, whoever is recording the validation is told it can be finalised.
     *
     * @param int $validationid
     * @return bool Told
     */
    public static function validator_confirmed(int $validationid): bool {
        global $USER;
        $validation = validation::get($validationid);
        $reviewed = validation::reviewed_hash($validation);
        foreach (validation::get_validators($validationid) as $validator) {
            if (validation::confirmation_state($validator, $reviewed) !== validation::CONFIRM_DONE) {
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
        $a = (object) ['name' => format_string($validation->name)];
        $sent = self::send(
            'handoff',
            $recorder,
            get_string('ntf_allconfirmed_subject', 'report_evidencereporter', $a),
            get_string('ntf_allconfirmed_body', 'report_evidencereporter', $a),
            new moodle_url('/report/evidencereporter/validation.php', ['id' => $validationid]),
            $a->name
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
        $a = (object) ['action' => shorten_text(trim($action), 200), 'from' => $from,
            'due' => $duedate ? dates::date($duedate) : get_string('ntf_nodue', 'report_evidencereporter')];
        $sent = self::send(
            'handoff',
            $ownerid,
            get_string('ntf_actionassigned_subject', 'report_evidencereporter', $a),
            get_string('ntf_actionassigned_body', 'report_evidencereporter', $a),
            new moodle_url('/report/evidencereporter/improvements.php'),
            get_string('ciregister', 'report_evidencereporter')
        );
        if ($sent) {
            self::log('actionassigned', $key, $ownerid, 'assigned');
        }
        return $sent;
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
            if (!$cm) {
                continue;
            }
            $parts = tool_fingerprint::changed($cm, json_decode((string) $review->toolhashes, true) ?: []);
            if (!$parts) {
                continue;
            }
            $state = substr(hash('sha256', json_encode(tool_fingerprint::parts($cm))), 0, 40);
            $saved = in_array('gradingform', $parts, true) ? tool_fingerprint::gradingform_saved($cm) : null;
            $who = $saved && $saved->userid && ($u = \core_user::get_user($saved->userid)) ? fullname($u) : '';
            $a = (object) (self::tool_words($cm) + ['parts' => tool_fingerprint::describe($parts),
                'reviewed' => dates::date((int) $review->timefinalised),
                'saved' => $who !== '' ? get_string(
                    'ntf_savedby',
                    'report_evidencereporter',
                    ['name' => $who, 'date' => dates::datetime($saved->time, 'strftimedatetimeshort')]
                ) : '']);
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
                    self::send(
                        'toolchanged',
                        $userid,
                        get_string('ntf_toolchanged_subject', 'report_evidencereporter', $a),
                        get_string('ntf_toolchanged_body', 'report_evidencereporter', $a),
                        new moodle_url('/report/evidencereporter/validation.php', ['id' => $review->id]),
                        format_string($review->name)
                    )
                ) {
                    self::log('toolchanged', 'cm:' . $cm->id, $userid, $state, $now);
                    $sent++;
                }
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
                try {
                    $cm = get_fast_modinfo((int) $record->course)->get_cm((int) $record->id);
                } catch (\moodle_exception $e) {
                    continue;
                }
                $a = (object) self::tool_words($cm);
                $url = new moodle_url('/report/evidencereporter/validation.php', ['courseid' => $cm->course]);
                $url->set_anchor('preuse');
                foreach (self::active(array_merge($managers, self::course_builders((int) $cm->course))) as $userid) {
                    if (self::sent('unreviewed', 'cm:' . $cm->id, $userid, 'new')) {
                        continue;
                    }
                    if (
                        self::send(
                            'toolchanged',
                            $userid,
                            get_string('ntf_unreviewed_subject', 'report_evidencereporter', $a),
                            get_string('ntf_unreviewed_body', 'report_evidencereporter', $a),
                            $url,
                            get_string('preusenew', 'report_evidencereporter')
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
