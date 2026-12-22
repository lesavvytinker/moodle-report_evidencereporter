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
 * The daily summary email: one message per person with what's waiting for them.
 *
 * - Assessors: submissions waiting over the amber or red marking threshold, and units ready to sign off.
 * - Whoever reconciles with the SMS: unit results recorded since the last summary.
 * - Compliance managers: units whose validation is overdue or due soon, and tools in courses starting soon (or running)
 *   with no current pre-use review.
 * - Anyone responsible for an action: actions due within a week, or overdue.
 *
 * Each line is sent once for each state; anything still overdue (or still waiting) comes back once a week.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class daily_summary {
    /** @var string Config: when the last summary was sent. */
    private const LASTRUN = 'dailysummarylast';

    /** @var array userid => [section => [line (stdClass text, url, kind, itemkey, state, repeat)]] */
    private array $lines = [];

    /** @var int */
    private int $now;

    /**
     * Constructor.
     *
     * @param int|null $now
     */
    public function __construct(?int $now = null) {
        $this->now = $now ?? time();
    }

    /**
     * Gather and send every summary.
     *
     * @return int Summaries sent
     */
    public function run(): int {
        $since = (int) get_config('report_evidencereporter', self::LASTRUN) ?: $this->now - DAYSECS;
        foreach ($this->courses() as $course) {
            $this->course_lines($course, $since);
        }
        $this->schedule_lines();
        $this->action_lines();
        $this->appeal_lines();
        $sent = $this->send_all();
        set_config(self::LASTRUN, $this->now, 'report_evidencereporter');
        return $sent;
    }

    /**
     * Lines gathered so far (for tests).
     *
     * @return array
     */
    public function get_lines(): array {
        return $this->lines;
    }

    /**
     * Add a line for a user, unless it was already sent for this state (or, repeating, within the week).
     *
     * @param int $userid
     * @param string $section marking, signoff, sms, schedule, preuse, actions
     * @param string $text
     * @param moodle_url|null $url
     * @param string $kind
     * @param string $itemkey
     * @param string $state
     * @param bool $repeat Mention again weekly while it stays the same
     */
    public function add(
        int $userid,
        string $section,
        string $text,
        ?moodle_url $url,
        string $kind,
        string $itemkey,
        string $state,
        bool $repeat = true
    ): void {
        if (notifications::sent($kind, $itemkey, $userid, $state, $repeat ? notifications::REPEAT_DAYS : 0, $this->now)) {
            return;
        }
        $this->lines[$userid][$section][] = (object) ['text' => $text, 'url' => $url, 'kind' => $kind,
            'itemkey' => $itemkey, 'state' => $state];
    }

    /**
     * Courses with assessments, current or ended in the last month.
     *
     * @return stdClass[]
     */
    private function courses(): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT c.id, c.fullname, c.shortname, c.startdate, c.enddate
               FROM {course} c
              WHERE c.id <> :site AND c.visible = 1 AND (c.enddate = 0 OR c.enddate > :recent)
                    AND EXISTS (SELECT 1 FROM {course_modules} cm
                                  JOIN {competency_modulecomp} mc ON mc.cmid = cm.id
                                 WHERE cm.course = c.id)
           ORDER BY c.fullname",
            ['site' => SITEID, 'recent' => $this->now - 30 * DAYSECS]
        );
    }

    /**
     * Marking, sign-off and results-for-SMS lines for one course; unreviewed tools if it's starting soon or running.
     *
     * @param stdClass $course
     * @param int $since
     */
    private function course_lines(stdClass $course, int $since): void {
        global $DB;
        $context = \context_course::instance($course->id);
        $name = format_string($course->fullname, true, ['context' => $context]);
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);

        $counts = marking::build((int) $course->id)->counts;
        $assessors = array_keys(get_enrolled_users($context, 'report/evidencereporter:marking', 0, 'u.id', null, 0, 0, true));
        if ($counts->amber || $counts->red) {
            $url = new moodle_url('/report/evidencereporter/marking.php', ['courseid' => $course->id]);
            [$amberdays, $reddays] = marking::get_thresholds();
            $text = $str('sum_marking', ['course' => $name, 'red' => $counts->red, 'amber' => $counts->amber,
                'reddays' => $reddays, 'amberdays' => $amberdays]);
            foreach ($assessors as $userid) {
                $this->add(
                    (int) $userid,
                    'marking',
                    $text,
                    $url,
                    'summarking',
                    'c:' . $course->id,
                    'r' . $counts->red . 'a' . $counts->amber
                );
            }
        }
        if ($counts->ready) {
            $url = new moodle_url('/report/evidencereporter/signoff.php', ['courseid' => $course->id]);
            $text = $str('sum_signoff', ['course' => $name, 'count' => $counts->ready]);
            foreach ($assessors as $userid) {
                if (has_capability('moodle/competency:competencygrade', $context, (int) $userid)) {
                    $this->add((int) $userid, 'signoff', $text, $url, 'sumsignoff', 'c:' . $course->id, 'n' . $counts->ready);
                }
            }
        }

        // Unit results recorded since the last summary.
        $unitids = array_keys(marking::get_units((int) $course->id));
        if ($unitids) {
            [$in, $params] = $DB->get_in_or_equal($unitids, SQL_PARAMS_NAMED);
            $results = $DB->count_records_select(
                'competency_usercompcourse',
                "courseid = :courseid AND competencyid $in AND grade IS NOT NULL AND timemodified > :since
                    AND timemodified <= :now",
                $params + ['courseid' => $course->id, 'since' => $since, 'now' => $this->now]
            );
            if ($results) {
                $text = $str('sum_sms', ['course' => $name, 'count' => $results]);
                $url = new moodle_url('/reportbuilder/index.php');
                foreach (get_users_by_capability(\context_system::instance(), 'report/evidencereporter:reconcile', 'u.id') as $u) {
                    $this->add((int) $u->id, 'sms', $text, $url, 'sumsms', 'c:' . $course->id . ':' . $this->now, 'new', false);
                }
            }
        }

        // Tools with no current pre-use review, in a course starting within a month or running.
        if ($course->startdate && $course->startdate <= $this->now + notifications::STARTING_DAYS * DAYSECS) {
            $unreviewed = [];
            foreach (marking::get_assessments((int) $course->id, $unitids) as $cmid => $assessment) {
                if (validation::tool_status((int) $cmid)->status !== 'reviewed') {
                    $unreviewed[(int) $cmid] = $assessment->cm->get_formatted_name();
                }
            }
            if ($unreviewed) {
                ksort($unreviewed);
                $text = $str('sum_preuse', ['course' => $name, 'count' => count($unreviewed),
                    'start' => dates::date((int) $course->startdate), 'tools' => implode(', ', $unreviewed)]);
                $url = new moodle_url('/report/evidencereporter/validation.php', ['courseid' => $course->id]);
                $url->set_anchor('preuse');
                foreach (notifications::compliance_managers() as $userid) {
                    $this->add(
                        $userid,
                        'preuse',
                        $text,
                        $url,
                        'sumpreuse',
                        'c:' . $course->id,
                        implode(',', array_keys($unreviewed))
                    );
                }
            }
        }
    }

    /**
     * Units whose validation is overdue or due within the schedule's "due soon" window.
     */
    private function schedule_lines(): void {
        $managers = notifications::compliance_managers();
        if (!$managers) {
            return;
        }
        $url = new moodle_url('/report/evidencereporter/schedule.php');
        foreach (validation_schedule::build(0, $this->now) as $unitid => $row) {
            if (!in_array($row->status, ['overdue', 'duesoon'], true)) {
                continue;
            }
            $text = get_string('sum_schedule_' . $row->status, 'report_evidencereporter', ['unit' => $row->unit->label,
                'due' => $row->due ? dates::date((int) $row->due) : '-']);
            foreach ($managers as $userid) {
                $this->add(
                    $userid,
                    'schedule',
                    $text,
                    $url,
                    'sumschedule',
                    'u:' . $unitid,
                    $row->status . ':' . $row->due,
                    $row->status === 'overdue'
                );
            }
        }
    }

    /**
     * Open actions due within a week, or overdue, for whoever is responsible.
     */
    private function action_lines(): void {
        $url = new moodle_url('/report/evidencereporter/improvements.php');
        foreach (improvements::get_all($this->now) as $item) {
            if ($item->status !== 'open' || !$item->ownerid || !$item->duedate) {
                continue;
            }
            if (!$item->overdue && $item->duedate > $this->now + notifications::DUE_DAYS * DAYSECS) {
                continue;
            }
            $state = $item->overdue ? 'overdue' : 'duesoon';
            $text = get_string('sum_action_' . $state, 'report_evidencereporter', ['action' => shorten_text(
                trim((string) ($item->action !== '' ? $item->action : $item->finding)),
                150
            ), 'due' => dates::date((int) $item->duedate)]);
            $this->add(
                (int) $item->ownerid,
                'actions',
                $text,
                $url,
                'sumaction',
                (string) $item->key,
                $state . ':' . $item->duedate,
                $state === 'overdue'
            );
        }
    }

    /**
     * Open appeals: no reviewer yet (compliance managers), due within a week or overdue (the reviewer, and the
     * compliance managers once overdue).
     */
    private function appeal_lines(): void {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal(appeals::OPEN, SQL_PARAMS_NAMED);
        $open = $DB->get_records_select(appeals::TABLE, "status $in", $params);
        $managers = notifications::compliance_managers();
        foreach ($open as $appeal) {
            $url = new moodle_url('/report/evidencereporter/appeals.php', ['id' => $appeal->id]);
            $learner = \core_user::get_user($appeal->userid);
            $a = ['learner' => $learner ? fullname($learner) : '', 'name' => appeals::subject($appeal),
                'due' => dates::date((int) $appeal->duedate)];
            $overdue = appeals::overdue($appeal, $this->now);
            $duesoon = !$overdue && (int) $appeal->duedate <= $this->now + notifications::DUE_DAYS * DAYSECS;
            if (!$appeal->reviewerid) {
                $text = get_string('sum_appeal_noreviewer', 'report_evidencereporter', $a);
                foreach ($managers as $userid) {
                    $this->add($userid, 'appeals', $text, $url, 'sumappeal', 'a:' . $appeal->id, 'noreviewer');
                }
            }
            if (!$overdue && !$duesoon) {
                continue;
            }
            $state = $overdue ? 'overdue' : 'duesoon';
            $text = get_string('sum_appeal_' . $state, 'report_evidencereporter', $a);
            $people = $appeal->reviewerid ? [(int) $appeal->reviewerid] : [];
            if ($overdue) {
                $people = array_merge($people, $managers);
            }
            foreach (array_unique($people) as $userid) {
                $this->add(
                    (int) $userid,
                    'appeals',
                    $text,
                    $url,
                    'sumappeal',
                    'a:' . $appeal->id,
                    $state . ':' . $appeal->duedate,
                    $overdue
                );
            }
        }
    }

    /**
     * One message per person, with a heading per section.
     *
     * @return int Sent
     */
    private function send_all(): int {
        $sections = ['appeals', 'marking', 'signoff', 'sms', 'preuse', 'schedule', 'actions'];
        $sent = 0;
        foreach ($this->lines as $userid => $bysection) {
            // The items are locked: each with its link. The wording around them is the site's.
            $locked = [];
            $count = 0;
            foreach ($sections as $section) {
                if (empty($bysection[$section])) {
                    continue;
                }
                $locked[] = [get_string('sum_section_' . $section, 'report_evidencereporter')];
                foreach ($bysection[$section] as $line) {
                    $locked[] = $line->url ? ['- ' . $line->text, $line->url] : ['- ' . $line->text];
                    $count++;
                }
            }
            $locked[] = [get_string('sum_footer', 'report_evidencereporter')];
            if (notifications::send_email('dailysummary', 'dailysummary', (int) $userid, ['count' => $count], $locked)) {
                $sent++;
                foreach ($bysection as $lines) {
                    foreach ($lines as $line) {
                        notifications::log($line->kind, $line->itemkey, (int) $userid, $line->state, $this->now);
                    }
                }
            }
        }
        return $sent;
    }
}
