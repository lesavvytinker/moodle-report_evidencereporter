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
 * Assessment appeals: a learner (or staff for them) appeals an assessment decision; a reviewer who didn't make the
 * decision is assigned; the outcome (upheld or not upheld, with reasons and what happens next) is recorded and the
 * learner told; it can be referred for independent review. Each appeal keeps the decision as it stood when lodged,
 * who made it, and the dates, so the RTO can show appeals were handled fairly and on time.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appeals {
    /** @var string Appeals. */
    public const TABLE = 'report_evidencereporter_apl';

    /** @var string Lodged, no reviewer yet. */
    public const LODGED = 'lodged';
    /** @var string A reviewer is assigned. */
    public const REVIEW = 'review';
    /** @var string Decided in the learner's favour. */
    public const UPHELD = 'upheld';
    /** @var string Decided: the original decision stands. */
    public const NOTUPHELD = 'notupheld';
    /** @var string Withdrawn. */
    public const WITHDRAWN = 'withdrawn';

    /** @var string[] Open statuses. */
    public const OPEN = [self::LODGED, self::REVIEW];
    /** @var string[] Every status, in order. */
    public const STATUSES = [self::LODGED, self::REVIEW, self::UPHELD, self::NOTUPHELD, self::WITHDRAWN];

    /** @var int Days to decide an appeal, unless the site sets otherwise. */
    public const DUE_DAYS = 21;

    /**
     * An appeal.
     *
     * @param int $id
     * @return stdClass|null
     */
    public static function get(int $id): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $id]) ?: null;
    }

    /**
     * A course's appeals, newest first; optionally one learner's.
     *
     * @param int $courseid
     * @param int $userid
     * @return stdClass[]
     */
    public static function for_course(int $courseid, int $userid = 0): array {
        global $DB;
        $params = ['courseid' => $courseid];
        if ($userid) {
            $params['userid'] = $userid;
        }
        return $DB->get_records(self::TABLE, $params, 'timelodged DESC, id DESC');
    }

    /**
     * Appeals in any of these courses.
     *
     * @param int[] $courseids
     * @return stdClass[]
     */
    public static function for_courses(array $courseids): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_values($courseids), SQL_PARAMS_NAMED);
        return $DB->get_records_select(self::TABLE, "courseid $in", $params, 'timelodged DESC, id DESC');
    }

    /**
     * Appeals about a unit: lodged against the unit, or against an assessment for it.
     *
     * @param int $unitid
     * @param int[] $courseids The unit's courses
     * @param int[] $cmids The unit's assessments
     * @return stdClass[]
     */
    public static function for_unit(int $unitid, array $courseids, array $cmids): array {
        return array_filter(
            self::for_courses($courseids),
            fn($a) => (int) $a->competencyid === $unitid || in_array((int) $a->cmid, array_map('intval', $cmids), true)
        );
    }

    /**
     * Days to decide an appeal.
     *
     * @return int
     */
    public static function due_days(): int {
        $days = (int) get_config('report_evidencereporter', 'appealdays');
        return $days > 0 ? $days : self::DUE_DAYS;
    }

    /**
     * May the user manage the course's appeals (see all, lodge for learners, assign reviewers, record outcomes)?
     *
     * @param int $courseid
     * @param int|null $userid
     * @return bool
     */
    public static function can_manage(int $courseid, ?int $userid = null): bool {
        return has_capability('report/evidencereporter:appeals', context_course::instance($courseid), $userid);
    }

    /**
     * May the current user see this appeal: managers, its learner, its reviewer?
     *
     * @param stdClass $appeal
     * @return bool
     */
    public static function can_view(stdClass $appeal): bool {
        global $USER;
        return self::can_manage((int) $appeal->courseid)
            || (int) $appeal->userid === (int) $USER->id
            || (int) $appeal->reviewerid === (int) $USER->id;
    }

    /**
     * Who made the decision appealed: the assessor who gave the result, and anyone who gave one of several marks for it.
     *
     * @param stdClass $appeal
     * @return int[] User IDs
     */
    public static function original_assessors(stdClass $appeal): array {
        return array_values(array_unique(array_filter(array_merge(
            [(int) $appeal->assessorid],
            multiple_markers::marker_ids((int) $appeal->cmid, (int) $appeal->userid)
        ))));
    }

    /**
     * May the current user record the outcome: its reviewer, or a manager who isn't the original assessor?
     *
     * @param stdClass $appeal
     * @return bool
     */
    public static function can_decide(stdClass $appeal): bool {
        global $USER;
        if (!in_array($appeal->status, self::OPEN, true) || !$appeal->reviewerid) {
            return false;
        }
        if (in_array((int) $USER->id, self::original_assessors($appeal), true)) {
            return false;
        }
        return (int) $appeal->reviewerid === (int) $USER->id || self::can_manage((int) $appeal->courseid);
    }

    /**
     * The decision being appealed, as it stands now: the learner's grade for the assessment, when it was given and by
     * whom; or the unit's rating in the course.
     *
     * @param int $courseid
     * @param int $userid
     * @param int $cmid
     * @param int $competencyid
     * @return stdClass {text, assessorid, time}
     */
    public static function current_decision(int $courseid, int $userid, int $cmid, int $competencyid): stdClass {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $decision = (object) ['text' => '', 'assessorid' => 0, 'time' => 0];
        if ($cmid) {
            $cm = get_fast_modinfo($courseid)->get_cm($cmid);
            $items = \grade_item::fetch_all(['courseid' => $courseid, 'itemtype' => 'mod', 'itemmodule' => $cm->modname,
                'iteminstance' => $cm->instance]) ?: [];
            foreach ($items as $item) {
                $grade = $item->get_grade($userid, false);
                if ($grade && $grade->finalgrade !== null) {
                    $decision->text = grade_format_gradevalue($grade->finalgrade, $item, true);
                    $decision->assessorid = (int) ($grade->usermodified ?: 0);
                    $decision->time = (int) ($grade->timemodified ?: 0);
                    break;
                }
            }
        }
        if ($decision->text === '' && $competencyid) {
            $rating = $DB->get_record('competency_usercompcourse', ['courseid' => $courseid, 'userid' => $userid,
                'competencyid' => $competencyid]);
            if ($rating && $rating->grade) {
                $competency = new \core_competency\competency($competencyid);
                $scale = $competency->get_scale();
                $decision->text = $scale->scale_items[(int) $rating->grade - 1] ?? (string) $rating->grade;
                $decision->assessorid = (int) $rating->usermodified;
                $decision->time = (int) $rating->timemodified;
            }
        }
        return $decision;
    }

    /**
     * Lodge an appeal. The decision appealed, who made it and when, are kept as they stand now.
     *
     * @param int $courseid
     * @param int $userid The learner
     * @param int $cmid The assessment (0 for a unit only)
     * @param int $competencyid The unit (0 for an assessment only)
     * @param string $grounds Why the learner disagrees
     * @param int|null $now
     * @return int The appeal's id
     */
    public static function lodge(
        int $courseid,
        int $userid,
        int $cmid,
        int $competencyid,
        string $grounds,
        ?int $now = null
    ): int {
        global $DB, $USER;
        $grounds = trim($grounds);
        if ($grounds === '' || (!$cmid && !$competencyid)) {
            throw new \invalid_parameter_exception('An appeal needs an assessment or unit, and grounds');
        }
        $now = $now ?? time();
        $decision = self::current_decision($courseid, $userid, $cmid, $competencyid);
        $id = (int) $DB->insert_record(self::TABLE, (object) [
            'courseid' => $courseid,
            'userid' => $userid,
            'cmid' => $cmid,
            'competencyid' => $competencyid,
            'decision' => \core_text::substr($decision->text, 0, 255),
            'assessorid' => $decision->assessorid,
            'timedecision' => $decision->time,
            'grounds' => $grounds,
            'lodgedby' => (int) $USER->id,
            'timelodged' => $now,
            'duedate' => $now + self::due_days() * DAYSECS,
            'status' => self::LODGED,
            'reviewerid' => 0,
            'timeassigned' => 0,
            'timemodified' => $now,
        ]);
        notifications::appeal_lodged(self::get($id));
        return $id;
    }

    /**
     * Staff who could review the appeal: those who can mark in the course, except the assessor who made the decision
     * and the learner.
     *
     * @param stdClass $appeal
     * @return string[] userid => name
     */
    public static function possible_reviewers(stdClass $appeal): array {
        $users = get_enrolled_users(
            context_course::instance($appeal->courseid),
            'report/evidencereporter:marking',
            0,
            'u.*',
            'u.lastname, u.firstname',
            0,
            0,
            true
        );
        $names = [];
        $assessors = self::original_assessors($appeal);
        foreach ($users as $user) {
            if (!in_array((int) $user->id, $assessors, true) && (int) $user->id !== (int) $appeal->userid) {
                $names[(int) $user->id] = fullname($user);
            }
        }
        return $names;
    }

    /**
     * Assign (or change) the reviewer. They can't be the assessor who made the decision, or the learner.
     *
     * @param stdClass $appeal
     * @param int $reviewerid
     * @param int $duedate 0 to keep it
     */
    public static function assign(stdClass $appeal, int $reviewerid, int $duedate = 0): void {
        global $DB;
        if (!in_array($appeal->status, self::OPEN, true)) {
            throw new \moodle_exception('appealclosed', 'report_evidencereporter');
        }
        if (
            !$reviewerid || in_array($reviewerid, self::original_assessors($appeal), true)
                || $reviewerid === (int) $appeal->userid
        ) {
            throw new \moodle_exception('appealreviewerindependent', 'report_evidencereporter');
        }
        $now = time();
        $DB->update_record(self::TABLE, (object) [
            'id' => $appeal->id,
            'reviewerid' => $reviewerid,
            'timeassigned' => $now,
            'duedate' => $duedate ?: (int) $appeal->duedate,
            'status' => self::REVIEW,
            'timemodified' => $now,
        ]);
        notifications::appeal_assigned(self::get((int) $appeal->id));
    }

    /**
     * Record the outcome and tell the learner.
     *
     * @param stdClass $appeal
     * @param bool $upheld
     * @param string $reasons Why
     * @param string $nextsteps What happens now (for example reassessment by another assessor, or the result changed)
     */
    public static function decide(stdClass $appeal, bool $upheld, string $reasons, string $nextsteps): void {
        global $DB, $USER;
        if (!self::can_decide($appeal)) {
            throw new \moodle_exception('appealcantdecide', 'report_evidencereporter');
        }
        if (trim($reasons) === '') {
            throw new \invalid_parameter_exception('An outcome needs reasons');
        }
        $now = time();
        $DB->update_record(self::TABLE, (object) [
            'id' => $appeal->id,
            'status' => $upheld ? self::UPHELD : self::NOTUPHELD,
            'outcome' => trim($reasons),
            'nextsteps' => trim($nextsteps),
            'decidedby' => (int) $USER->id,
            'timedecided' => $now,
            'timemodified' => $now,
        ]);
        if (notifications::appeal_decided(self::get((int) $appeal->id))) {
            $DB->set_field(self::TABLE, 'timenotified', $now, ['id' => $appeal->id]);
        }
    }

    /**
     * Withdraw an open appeal (the learner, or staff for them), with a note.
     *
     * @param stdClass $appeal
     * @param string $note
     */
    public static function withdraw(stdClass $appeal, string $note): void {
        global $DB, $USER;
        if (!in_array($appeal->status, self::OPEN, true)) {
            throw new \moodle_exception('appealclosed', 'report_evidencereporter');
        }
        $now = time();
        $DB->update_record(self::TABLE, (object) [
            'id' => $appeal->id,
            'status' => self::WITHDRAWN,
            'outcome' => trim($note),
            'decidedby' => (int) $USER->id,
            'timedecided' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Record that a decided appeal was referred for independent review (outside the RTO).
     *
     * @param stdClass $appeal
     * @param string $to Who to
     * @param string $note
     */
    public static function refer(stdClass $appeal, string $to, string $note): void {
        global $DB;
        if (!in_array($appeal->status, [self::UPHELD, self::NOTUPHELD], true)) {
            throw new \moodle_exception('appealnotdecided', 'report_evidencereporter');
        }
        $DB->update_record(self::TABLE, (object) [
            'id' => $appeal->id,
            'externalto' => \core_text::substr(trim($to), 0, 255),
            'externalnote' => trim($note),
            'timeexternal' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Is an open appeal past its due date?
     *
     * @param stdClass $appeal
     * @param int|null $now
     * @return bool
     */
    public static function overdue(stdClass $appeal, ?int $now = null): bool {
        return in_array($appeal->status, self::OPEN, true) && (int) $appeal->duedate && (int) $appeal->duedate < ($now ?? time());
    }

    /**
     * Days from lodging to the decision (or to now, if open).
     *
     * @param stdClass $appeal
     * @param int|null $now
     * @return int
     */
    public static function days_taken(stdClass $appeal, ?int $now = null): int {
        $end = (int) $appeal->timedecided ?: ($now ?? time());
        return (int) floor(max(0, $end - (int) $appeal->timelodged) / DAYSECS);
    }

    /**
     * What's appealed, in words: the assessment and/or the unit.
     *
     * @param stdClass $appeal
     * @return string
     */
    public static function subject(stdClass $appeal): string {
        global $DB;
        $parts = [];
        if ($appeal->cmid) {
            try {
                $parts[] = get_fast_modinfo($appeal->courseid)->get_cm($appeal->cmid)->get_formatted_name();
            } catch (\moodle_exception $e) {
                $parts[] = get_string('appealdeletedactivity', 'report_evidencereporter');
            }
        }
        if ($appeal->competencyid) {
            $competency = $DB->get_record('competency', ['id' => $appeal->competencyid], 'id, shortname, idnumber');
            if ($competency) {
                $parts[] = scope::unit_label($competency);
            }
        }
        return implode(' · ', $parts);
    }

    /**
     * Status in words.
     *
     * @param stdClass $appeal
     * @return string
     */
    public static function status_text(stdClass $appeal): string {
        return get_string('appealstatus_' . $appeal->status, 'report_evidencereporter');
    }

    /**
     * Counts for the compliance dashboard: open and overdue.
     *
     * @param stdClass[] $appeals
     * @param int|null $now
     * @return stdClass {open, overdue, total}
     */
    public static function counts(array $appeals, ?int $now = null): stdClass {
        $open = array_filter($appeals, fn($a) => in_array($a->status, self::OPEN, true));
        return (object) [
            'total' => count($appeals),
            'open' => count($open),
            'overdue' => count(array_filter($open, fn($a) => self::overdue($a, $now))),
        ];
    }

    /**
     * Delete a course's appeals (the course was deleted), or the given learners'.
     *
     * @param int $courseid
     * @param int[]|null $userids
     */
    public static function delete_for_course(int $courseid, ?array $userids = null): void {
        global $DB;
        if ($userids === null) {
            $DB->delete_records(self::TABLE, ['courseid' => $courseid]);
            return;
        }
        if ($userids) {
            [$in, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
            $DB->delete_records_select(self::TABLE, "courseid = :courseid AND userid $in", $params + ['courseid' => $courseid]);
        }
    }

    /**
     * Staff who took part become anonymous (0): who lodged it for the learner, the assessor, the reviewer, who decided.
     *
     * @param int $courseid
     * @param int[] $userids
     */
    public static function anonymise_staff(int $courseid, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['courseid'] = $courseid;
        foreach (['lodgedby', 'assessorid', 'reviewerid', 'decidedby'] as $field) {
            $DB->set_field_select(self::TABLE, $field, 0, "courseid = :courseid AND $field $in", $params);
        }
    }

    /**
     * A learner's appeals as HTML, for evidence packs.
     *
     * @param stdClass[] $appeals
     * @param identity|null $identity
     * @return string
     */
    public static function record_html(array $appeals, ?identity $identity = null): string {
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
        $person = function (int $userid) use ($identity): string {
            $user = $userid ? \core_user::get_user($userid) : null;
            if (!$user) {
                return '';
            }
            return $identity ? $identity->staff(fullname($user)) : fullname($user);
        };
        $text = fn(string $t) => $identity ? $identity->text($t) : $t;
        $row = fn(string $label, string $value) => '<tr><th width="30%">' . s($label) . '</th><td>' . $value . '</td></tr>';
        $html = '';
        foreach ($appeals as $appeal) {
            $html .= '<h2>' . s($str('appeal') . ': ' . self::subject($appeal)) . '</h2>'
                . '<table border="1" cellpadding="4" width="100%">'
                . $row(get_string('status'), s(self::status_text($appeal)))
                . $row($str('appealdecision'), s(trim($appeal->decision . ($appeal->assessorid
                    ? ', ' . $person((int) $appeal->assessorid) : '') . ($appeal->timedecision
                    ? ', ' . dates::date((int) $appeal->timedecision) : ''), ', ')))
                . $row($str('appeallodged'), s(dates::date((int) $appeal->timelodged)
                    . ((int) $appeal->lodgedby !== (int) $appeal->userid && $appeal->lodgedby
                        ? ' (' . $str('appeallodgedfor', $person((int) $appeal->lodgedby)) . ')' : '')))
                . $row($str('appealgrounds'), nl2br(s($text((string) $appeal->grounds))))
                . $row($str('appealdue'), s(dates::date((int) $appeal->duedate)))
                . $row($str('appealreviewer'), s($appeal->reviewerid ? $person((int) $appeal->reviewerid)
                    . ', ' . dates::date((int) $appeal->timeassigned) : '-'));
            if ($appeal->timedecided) {
                $html .= $row($str('appealdecided'), s(dates::date((int) $appeal->timedecided) . ', '
                        . $person((int) $appeal->decidedby) . ' · ' . $str('appealdays', self::days_taken($appeal))))
                    . $row($str('appealoutcome'), nl2br(s($text((string) $appeal->outcome))));
                if ((string) $appeal->nextsteps !== '') {
                    $html .= $row($str('appealnextsteps'), nl2br(s($text((string) $appeal->nextsteps))));
                }
                $html .= $row($str('appealnotified'), s($appeal->timenotified
                    ? dates::datetime((int) $appeal->timenotified) : '-'));
            }
            if ($appeal->timeexternal) {
                $html .= $row($str('appealexternal'), s(dates::date((int) $appeal->timeexternal) . ': ' . $appeal->externalto
                    . ((string) $appeal->externalnote !== '' ? ' · ' . $text((string) $appeal->externalnote) : '')));
            }
            $html .= '</table><br>';
        }
        return $html;
    }
}
