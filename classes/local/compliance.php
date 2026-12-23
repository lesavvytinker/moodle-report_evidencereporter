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
 * Compliance dashboard: everything for a qualification (a course category) in one place, a unit at a time or a learner at
 * a time. Each unit gets a red, amber or green light from what the suite already knows: pre-use reviews of its tools,
 * mapping gaps, when it was last validated and is next due, assessors' credentials, open improvement actions, and its
 * learners' results. A unit's audit pack pulls the records together in one download; its learners' evidence packs go
 * through bulk downloads.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class compliance {
    /** @var string Something needs fixing before an audit. */
    public const RED = 'red';
    /** @var string Something to keep an eye on. */
    public const AMBER = 'amber';
    /** @var string Nothing found. */
    public const GREEN = 'green';

    /** @var string[] Learner statuses for a unit, in the order shown. */
    public const LEARNER_STATUSES = ['competent', 'notyetcompetent', 'inprogress', 'notstarted'];

    /**
     * Every unit delivered in a category, with its light and what's behind it.
     *
     * @param int $categoryid
     * @param int|null $now
     * @param int[]|null $only Just these units (default every unit in the category)
     * @return stdClass[] unitid => schedule row (see {@see validation_schedule::build()}) plus courseids, cms (cm_info[]),
     *     gaps, learners (userid => course ids), competent, assessors (userid => credential status or null),
     *     credentialissues, improvements (open items), overdueactions, level, reasons (string[])
     */
    public static function units(int $categoryid, ?int $now = null, ?array $only = null): array {
        global $DB;
        $now = $now ?? time();
        $rows = validation_schedule::sort(validation_schedule::build($categoryid, $now, $only));
        $improvements = array_filter(improvements::get_all($now), fn($i) => $i->status === 'open');
        // Courses are shared by the units they deliver (clusters): look each up once.
        $learnersof = [];
        $assessorsof = [];
        $credential = [];
        foreach ($rows as $unitid => $row) {
            $row->courseids = $row->unit->courseids;
            $row->cms = [];
            $row->gaps = 0;
            $row->learners = [];
            $row->assessors = [];
            foreach ($row->courseids as $courseid) {
                foreach (marking::get_assessments($courseid, [$unitid]) as $cmid => $assessment) {
                    $row->cms[(int) $cmid] = $assessment->cm;
                }
                $row->gaps += (int) mapping_matrix::build($courseid, $unitid)->gaps;
                $learnersof[$courseid] ??= array_keys(marking::get_learners($courseid));
                foreach ($learnersof[$courseid] as $userid) {
                    $row->learners[(int) $userid][] = $courseid;
                }
                if (!isset($assessorsof[$courseid])) {
                    $context = \context_course::instance($courseid);
                    $enrolled = get_enrolled_users($context, 'report/evidencereporter:marking', 0, 'u.id');
                    $assessorsof[$courseid] = array_keys($enrolled);
                }
                foreach ($assessorsof[$courseid] as $userid) {
                    $credential[$userid] ??= credentials::status((int) $userid, $now);
                    $row->assessors[(int) $userid] = $credential[$userid];
                }
            }
            $row->competent = self::count_competent($unitid, $row->courseids, array_keys($row->learners));
            $row->credentialissues = count(array_filter(
                $row->assessors,
                fn($s) => in_array($s, [credentials::LAPSED, credentials::MISSING], true)
            ));
            $row->improvements = self::unit_improvements($improvements, $unitid, $row->courseids, array_keys($row->cms));
            $row->overdueactions = count(array_filter($row->improvements, fn($i) => $i->overdue));
            $row->appeals = appeals::for_unit((int) $unitid, $row->courseids, array_keys($row->cms));
            $row->appealcounts = appeals::counts($row->appeals, $now);
            $row->notindependent = self::last_not_independent((int) $unitid);
            [$row->level, $row->reasons] = self::level($row);
        }
        return $rows;
    }

    /** @var string Cache of each unit's summary row. */
    public const CACHE = 'compliance';
    /** @var int Units checked per batch while building the summaries. */
    public const BATCH = 5;
    /** @var string[] Columns the list can be sorted by. */
    public const SORTS = ['light', 'unit', 'qualification', 'tools', 'gaps', 'validation', 'assessors', 'actions', 'appeals',
        'learners'];
    /** @var string[] Problems the list can be filtered to. */
    public const ISSUES = ['notreviewed', 'changed', 'gaps', 'validation', 'credentials', 'actions', 'appeals', 'notools'];

    /**
     * A unit's row cut down to what the list, filters, sorting and tiles need (it's cached).
     *
     * @param stdClass $row From {@see units()}
     * @param int $categoryid The category chosen (for the qualification each course sits in)
     * @param int|null $now
     * @return stdClass
     */
    public static function summary(stdClass $row, int $categoryid, ?int $now = null): stdClass {
        $branches = [];
        foreach ($row->courseids as $courseid) {
            $branch = self::branch((int) $courseid, $categoryid);
            $branches[$branch->id] = $branch->name;
        }
        $actions = [];
        foreach ($row->improvements as $item) {
            $actions[$item->key] = (bool) $item->overdue;
        }
        return (object) [
            'unitid' => (int) $row->unit->id,
            'label' => (string) $row->unit->label,
            'courseids' => array_map('intval', $row->courseids),
            'courses' => array_values($row->courses),
            'branches' => $branches,
            'level' => $row->level,
            'reasons' => $row->reasons,
            'tools' => (int) $row->tools,
            'toolsnotreviewed' => (int) $row->toolsnotreviewed,
            'toolschanged' => (int) $row->toolschanged,
            'gaps' => (int) $row->gaps,
            'status' => $row->status,
            'due' => (int) $row->due,
            'assessors' => count($row->assessors),
            'credentialissues' => (int) $row->credentialissues,
            'assessorissues' => array_keys(array_filter(
                $row->assessors,
                fn($st) => in_array($st, [credentials::LAPSED, credentials::MISSING], true)
            )),
            'actions' => count($row->improvements),
            'overdueactions' => (int) $row->overdueactions,
            'actionkeys' => $actions,
            'appealsopen' => (int) ($row->appealcounts->open ?? 0),
            'appealsoverdue' => (int) ($row->appealcounts->overdue ?? 0),
            'learnerids' => array_map('intval', array_keys($row->learners)),
            'competent' => (int) $row->competent,
            'time' => $now ?? time(),
        ];
    }

    /**
     * The branch of the chosen category a course sits in: the chosen category's child that holds it (usually the
     * qualification when the top level is chosen), or the chosen category itself.
     *
     * @param int $courseid
     * @param int $categoryid
     * @return stdClass id, name
     */
    public static function branch(int $courseid, int $categoryid): stdClass {
        static $paths = [];
        $course = get_course($courseid);
        $category = \core_course_category::get((int) $course->category, IGNORE_MISSING, true);
        $path = $category ? array_map('intval', array_values(array_filter(explode('/', $category->path)))) : [];
        $at = $categoryid ? array_search($categoryid, $path, true) : -1;
        $id = $at === false ? (int) $course->category : ($path[$at + 1] ?? ($categoryid ?: (int) $course->category));
        if (!isset($paths[$id])) {
            $branch = \core_course_category::get($id, IGNORE_MISSING, true);
            $paths[$id] = $branch ? format_string($branch->name) : '';
        }
        return (object) ['id' => $id, 'name' => $paths[$id]];
    }

    /**
     * Cache key for a unit's summary (its courses are part of it, so a new course means a fresh check).
     *
     * @param int $unitid
     * @param int[] $courseids
     * @param int $categoryid
     * @return string
     */
    private static function cache_key(int $unitid, array $courseids, int $categoryid): string {
        sort($courseids);
        return 'u' . $unitid . 'c' . $categoryid . 'h' . substr(sha1(implode(',', $courseids)), 0, 16);
    }

    /**
     * Every unit's summary for a category, from the cache where it's there; units not yet checked are checked a few at
     * a time until the time budget runs out, so a big category (or the top level) builds over a few page loads instead
     * of timing out.
     *
     * @param int $categoryid
     * @param int $budget Seconds to spend checking units on this request
     * @param bool $refresh Check every unit again
     * @param int|null $now
     * @return stdClass rows (unitid => summary), pending (units still to check), total, checkedat (oldest check)
     */
    public static function summaries(int $categoryid, int $budget = 15, bool $refresh = false, ?int $now = null): stdClass {
        $now = $now ?? time();
        $start = microtime(true);
        $cache = \cache::make('report_evidencereporter', self::CACHE);
        $units = validation_schedule::get_units($categoryid);
        $keys = [];
        foreach ($units as $unitid => $unit) {
            $keys[(int) $unitid] = self::cache_key((int) $unitid, $unit->courseids, $categoryid);
        }
        if ($refresh) {
            self::forget($categoryid);
        }
        $cached = $keys ? $cache->get_many(array_values($keys)) : [];
        $rows = [];
        $todo = [];
        foreach ($keys as $unitid => $key) {
            if (!empty($cached[$key])) {
                $rows[$unitid] = $cached[$key];
            } else {
                $todo[] = $unitid;
            }
        }
        while ($todo && microtime(true) - $start < $budget) {
            $batch = array_splice($todo, 0, self::BATCH);
            $store = [];
            foreach (self::units($categoryid, $now, $batch) as $unitid => $row) {
                $rows[(int) $unitid] = self::summary($row, $categoryid, $now);
                $store[$keys[(int) $unitid]] = $rows[(int) $unitid];
            }
            $cache->set_many($store);
        }
        $times = array_map(fn($r) => (int) $r->time, $rows);
        return (object) [
            'rows' => $rows,
            'pending' => count($todo),
            'total' => count($keys),
            'checkedat' => $times ? min($times) : $now,
        ];
    }

    /**
     * Forget a category's cached summaries, so every unit is checked again.
     *
     * @param int $categoryid
     */
    public static function forget(int $categoryid): void {
        $keys = [];
        foreach (validation_schedule::get_units($categoryid) as $unitid => $unit) {
            $keys[] = self::cache_key((int) $unitid, $unit->courseids, $categoryid);
        }
        if ($keys) {
            \cache::make('report_evidencereporter', self::CACHE)->delete_many($keys);
        }
    }

    /**
     * Keep a unit's cached summary up to date after checking it in full (the unit page).
     *
     * @param stdClass $row From {@see units()}
     * @param int $categoryid
     */
    public static function remember(stdClass $row, int $categoryid): void {
        $cache = \cache::make('report_evidencereporter', self::CACHE);
        $cache->set(self::cache_key((int) $row->unit->id, $row->courseids, $categoryid), self::summary($row, $categoryid));
    }

    /**
     * Does a summary have a problem of this kind?
     *
     * @param stdClass $s
     * @param string $issue One of {@see ISSUES}
     * @return bool
     */
    public static function has_issue(stdClass $s, string $issue): bool {
        switch ($issue) {
            case 'notreviewed':
                return $s->toolsnotreviewed > 0;
            case 'changed':
                return $s->toolschanged > 0;
            case 'gaps':
                return $s->gaps > 0;
            case 'validation':
                return in_array($s->status, ['overdue', 'duesoon', 'never'], true);
            case 'credentials':
                return $s->credentialissues > 0;
            case 'actions':
                return $s->actions > 0;
            case 'appeals':
                return $s->appealsopen > 0;
            case 'notools':
                return $s->tools === 0;
        }
        return true;
    }

    /**
     * Filter and sort summaries.
     *
     * @param stdClass[] $rows
     * @param array $filters light (red, amber, green), issue (see {@see ISSUES}), branch (category id), unit (text)
     * @param string $sort One of {@see SORTS}
     * @param bool $desc
     * @return stdClass[]
     */
    public static function filter_sort(array $rows, array $filters, string $sort = 'light', bool $desc = false): array {
        $light = (string) ($filters['light'] ?? '');
        $issue = (string) ($filters['issue'] ?? '');
        $branch = (int) ($filters['branch'] ?? 0);
        $text = \core_text::strtolower(trim((string) ($filters['unit'] ?? '')));
        $rows = array_filter($rows, function ($s) use ($light, $issue, $branch, $text) {
            return ($light === '' || $s->level === $light)
                && ($issue === '' || self::has_issue($s, $issue))
                && (!$branch || isset($s->branches[$branch]))
                && ($text === '' || strpos(\core_text::strtolower($s->label . ' ' . implode(' ', $s->courses)), $text) !== false);
        });
        $order = [self::RED => 0, self::AMBER => 1, self::GREEN => 2];
        $validation = ['overdue' => 0, 'never' => 1, 'duesoon' => 2, 'ok' => 3];
        $key = function (stdClass $s) use ($sort, $order, $validation) {
            switch ($sort) {
                case 'unit':
                    return [\core_text::strtolower($s->label)];
                case 'qualification':
                    return [\core_text::strtolower(implode(', ', $s->branches)), \core_text::strtolower($s->label)];
                case 'tools':
                    return [-$s->toolsnotreviewed, -$s->toolschanged, $s->tools];
                case 'gaps':
                    return [-$s->gaps];
                case 'validation':
                    return [$validation[$s->status] ?? 9, $s->due ?: PHP_INT_MAX];
                case 'assessors':
                    return [-$s->credentialissues, -$s->assessors];
                case 'actions':
                    return [-$s->overdueactions, -$s->actions];
                case 'appeals':
                    return [-$s->appealsoverdue, -$s->appealsopen];
                case 'learners':
                    $n = count($s->learnerids);
                    return [$n ? $s->competent / $n : 2, -$n];
            }
            return [$order[$s->level] ?? 3, -count($s->reasons)];
        };
        uasort($rows, function ($a, $b) use ($key, $desc) {
            $cmp = $key($a) <=> $key($b);
            if ($cmp === 0) {
                return strcmp($a->label, $b->label);
            }
            return $desc ? -$cmp : $cmp;
        });
        return $rows;
    }

    /**
     * Red, amber or green, and why.
     *
     * @param stdClass $row
     * @return array [level, reasons string[]]
     */
    public static function level(stdClass $row): array {
        $str = fn($k, $a = null) => terms::str($k, $a);
        $red = [];
        $amber = [];
        if ($row->toolsnotreviewed) {
            $red[] = $str('cmreason_notreviewed', $row->toolsnotreviewed);
        }
        if ($row->gaps) {
            $red[] = $str('cmreason_gaps', $row->gaps);
        }
        if ($row->status === 'overdue') {
            $red[] = $str('cmreason_overdue');
        } else if ($row->status === 'duesoon') {
            $amber[] = $str('cmreason_duesoon');
        } else if ($row->status === 'never') {
            $amber[] = $str('cmreason_never');
        }
        if (!empty($row->notindependent)) {
            $amber[] = get_string('cmreason_notindependent', 'report_evidencereporter');
        }
        if ($row->credentialissues) {
            $red[] = $str('cmreason_credentials', $row->credentialissues);
        }
        if ($row->overdueactions) {
            $red[] = $str('cmreason_overdueactions', $row->overdueactions);
        } else if ($row->improvements) {
            $amber[] = $str('cmreason_openactions', count($row->improvements));
        }
        if ($row->toolschanged) {
            $amber[] = $str('cmreason_changed', $row->toolschanged);
        }
        if (!empty($row->appealcounts->overdue)) {
            $red[] = $str('cmreason_appealsoverdue', $row->appealcounts->overdue);
        } else if (!empty($row->appealcounts->open)) {
            $amber[] = $str('cmreason_appealsopen', $row->appealcounts->open);
        }
        if (!$row->tools) {
            $red[] = $str('cmreason_notools');
        }
        $level = $red ? self::RED : ($amber ? self::AMBER : self::GREEN);
        return [$level, array_merge($red, $amber)];
    }

    /**
     * Totals for the tiles at the top of the dashboard, from the summaries.
     *
     * @param stdClass[] $rows From {@see summaries()}
     * @return stdClass units, red, amber, green, notreviewed, gaps, overdue (validations overdue or never done),
     *     credentialissues (assessors), openactions, overdueactions, learners, competent, appeals (open)
     */
    public static function totals_from_summaries(array $rows): stdClass {
        $totals = (object) ['units' => count($rows), 'red' => 0, 'amber' => 0, 'green' => 0, 'notreviewed' => 0, 'gaps' => 0,
            'overdue' => 0, 'credentialissues' => 0, 'openactions' => 0, 'overdueactions' => 0, 'learners' => 0,
            'competent' => 0, 'appeals' => 0];
        $issues = [];
        $actions = [];
        $learners = [];
        foreach ($rows as $s) {
            $totals->{$s->level}++;
            $totals->notreviewed += $s->toolsnotreviewed;
            $totals->gaps += $s->gaps;
            $totals->overdue += in_array($s->status, ['overdue', 'never'], true) ? 1 : 0;
            $totals->competent += $s->competent;
            $totals->appeals += $s->appealsopen;
            $issues += array_flip($s->assessorissues);
            $actions = $s->actionkeys + $actions;
            $learners += array_flip($s->learnerids);
        }
        $totals->credentialissues = count($issues);
        $totals->openactions = count($actions);
        $totals->overdueactions = count(array_filter($actions));
        $totals->learners = count($learners);
        return $totals;
    }

    /**
     * Totals for the tiles at the top of the dashboard, from full rows.
     *
     * @param stdClass[] $rows From {@see units()}
     * @return stdClass See {@see totals_from_summaries()}
     */
    public static function totals(array $rows): stdClass {
        $totals = (object) ['units' => count($rows), 'red' => 0, 'amber' => 0, 'green' => 0, 'notreviewed' => 0, 'gaps' => 0,
            'overdue' => 0, 'credentialissues' => 0, 'openactions' => 0, 'overdueactions' => 0, 'learners' => 0,
            'competent' => 0];
        $assessors = [];
        $actions = [];
        $learners = [];
        foreach ($rows as $row) {
            $totals->{$row->level}++;
            $totals->notreviewed += $row->toolsnotreviewed;
            $totals->gaps += $row->gaps;
            $totals->overdue += in_array($row->status, ['overdue', 'never'], true) ? 1 : 0;
            $totals->competent += $row->competent;
            foreach ($row->assessors as $userid => $status) {
                $assessors[$userid] = $status;
            }
            foreach ($row->improvements as $item) {
                $actions[$item->key] = $item;
            }
            $learners += array_flip(array_keys($row->learners));
        }
        $totals->credentialissues = count(array_filter(
            $assessors,
            fn($s) => in_array($s, [credentials::LAPSED, credentials::MISSING], true)
        ));
        $totals->openactions = count($actions);
        $totals->overdueactions = count(array_filter($actions, fn($i) => $i->overdue));
        $totals->learners = count($learners);
        return $totals;
    }

    /**
     * How many of the learners have the unit rated Competent in one of its courses.
     *
     * @param int $unitid
     * @param int[] $courseids
     * @param int[] $userids
     * @return int
     */
    private static function count_competent(int $unitid, array $courseids, array $userids): int {
        global $DB;
        if (!$courseids || !$userids) {
            return 0;
        }
        [$csql, $cparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cc');
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'cu');
        return (int) $DB->count_records_sql(
            "SELECT COUNT(DISTINCT userid)
               FROM {competency_usercompcourse}
              WHERE competencyid = :unitid AND proficiency = 1 AND courseid {$csql} AND userid {$usql}",
            $cparams + $uparams + ['unitid' => $unitid]
        );
    }

    /**
     * Open improvement actions about a unit: raised on its courses or tools, or found in its validations and
     * pre-use reviews.
     *
     * @param stdClass[] $items From {@see improvements::get_all()}
     * @param int $unitid
     * @param int[] $courseids
     * @param int[] $cmids
     * @return stdClass[]
     */
    private static function unit_improvements(array $items, int $unitid, array $courseids, array $cmids): array {
        $validationids = array_keys(self::validations($unitid, $cmids));
        return array_values(array_filter($items, function ($item) use ($courseids, $cmids, $validationids) {
            if ($item->validationid) {
                return in_array($item->validationid, $validationids, true);
            }
            if ($item->cmid) {
                return in_array($item->cmid, $cmids, true);
            }
            return $item->courseid && in_array($item->courseid, $courseids, true);
        }));
    }

    /**
     * The unit's validations (samples that include it) and pre-use reviews (of its tools), newest first.
     *
     * @param int $unitid
     * @param int[] $cmids
     * @return stdClass[] id => validation record
     */
    public static function validations(int $unitid, array $cmids): array {
        global $DB;
        $ids = $DB->get_fieldset_sql(
            "SELECT DISTINCT v.id
               FROM {" . validation::TABLE . "} v
               JOIN {" . sampling::ITEMS . "} si ON si.sampleid = v.sampleid AND si.removed = 0
              WHERE v.type = :post AND si.competencyid = :unitid",
            ['post' => validation::TYPE_POST, 'unitid' => $unitid]
        );
        if ($cmids) {
            [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
            $ids = array_merge($ids, $DB->get_fieldset_select(
                validation::TABLE,
                'id',
                "type = :pre AND cmid {$insql}",
                $params + ['pre' => validation::TYPE_PRE]
            ));
        }
        // Reviews carried by copies restored at rollover.
        foreach ($cmids as $cmid) {
            $review = validation::latest_preuse((int) $cmid);
            if ($review && !empty($review->carriedfor)) {
                $ids[] = (int) $review->id;
            }
        }
        if (!$ids) {
            return [];
        }
        $records = $DB->get_records_list(validation::TABLE, 'id', array_unique($ids));
        uasort($records, fn($a, $b) => [(int) $b->timefinalised, (int) $b->id] <=> [(int) $a->timefinalised, (int) $a->id]);
        return $records;
    }

    /**
     * Whether the unit's latest finalised validation was decided only by people involved in the training or assessment.
     *
     * @param int $unitid
     * @return bool
     */
    private static function last_not_independent(int $unitid): bool {
        foreach (self::validations($unitid, []) as $validation) {
            if (validation::is_final($validation)) {
                return validation::not_independent($validation);
            }
        }
        return false;
    }

    /**
     * Each learner's status in the unit: Competent or Not yet competent when rated in one of its courses; otherwise in
     * progress when any of its assessments has a grade or submission, else not started.
     *
     * @param stdClass $row From {@see units()}
     * @return stdClass[] userid => user, status, courseids
     */
    public static function learner_statuses(stdClass $row): array {
        global $DB;
        $userids = array_keys($row->learners);
        if (!$userids) {
            return [];
        }
        $unitid = (int) $row->unit->id;
        [$csql, $cparams] = $DB->get_in_or_equal($row->courseids, SQL_PARAMS_NAMED, 'lc');
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'lu');
        $rated = [];
        foreach (
            $DB->get_records_select(
                'competency_usercompcourse',
                "competencyid = :unitid AND grade IS NOT NULL AND courseid {$csql} AND userid {$usql}",
                $cparams + $uparams + ['unitid' => $unitid],
                '',
                'id, userid, proficiency'
            ) as $r
        ) {
            $rated[(int) $r->userid] = max($rated[(int) $r->userid] ?? 0, (int) $r->proficiency);
        }
        $started = [];
        if ($row->cms) {
            $items = [];
            foreach ($row->cms as $cm) {
                $items[] = ['m' => $cm->modname, 'i' => (int) $cm->instance, 'c' => (int) $cm->course];
            }
            foreach ($items as $n => $item) {
                $itemid = $DB->get_field('grade_items', 'id', ['itemtype' => 'mod', 'itemmodule' => $item['m'],
                    'iteminstance' => $item['i'], 'courseid' => $item['c'], 'itemnumber' => 0]);
                if (!$itemid) {
                    continue;
                }
                foreach (
                    $DB->get_fieldset_select(
                        'grade_grades',
                        'userid',
                        "itemid = :itemid AND userid {$usql} AND (finalgrade IS NOT NULL OR timemodified > 0)",
                        $uparams + ['itemid' => $itemid]
                    ) as $userid
                ) {
                    $started[(int) $userid] = true;
                }
            }
        }
        $users = $DB->get_records_list('user', 'id', $userids);
        $result = [];
        foreach ($row->learners as $userid => $courseids) {
            if (!isset($users[$userid])) {
                continue;
            }
            $status = isset($rated[$userid]) ? ($rated[$userid] ? 'competent' : 'notyetcompetent')
                : (!empty($started[$userid]) ? 'inprogress' : 'notstarted');
            $result[$userid] = (object) ['user' => $users[$userid], 'status' => $status, 'courseids' => $courseids];
        }
        uasort($result, fn($a, $b) => [$a->user->lastname, $a->user->firstname] <=> [$b->user->lastname, $b->user->firstname]);
        return $result;
    }

    /**
     * The learners in a category's courses that deliver units, by name, optionally filtered by name or email.
     *
     * @param int $categoryid
     * @param string $search
     * @return stdClass[] userid => user
     */
    public static function find_learners(int $categoryid, string $search = ''): array {
        $result = [];
        foreach (validation_schedule::get_units($categoryid) as $unit) {
            foreach ($unit->courseids as $courseid) {
                $result += marking::get_learners($courseid);
            }
        }
        global $DB;
        // Full records, for searching by email and ID number.
        $result = $result ? $DB->get_records_list('user', 'id', array_keys($result)) : [];
        $search = \core_text::strtolower(trim($search));
        if ($search !== '') {
            $result = array_filter($result, fn($u) => str_contains(
                \core_text::strtolower(fullname($u) . ' ' . $u->email . ' ' . $u->idnumber),
                $search
            ));
        }
        uasort($result, fn($a, $b) => [$a->lastname, $a->firstname] <=> [$b->lastname, $b->firstname]);
        return $result;
    }

    /**
     * Build a unit's audit pack: an index, the unit's records and its learners' results, in one ZIP. Learners'
     * evidence packs aren't in it (see {@see queue_learner_packs()}).
     *
     * @param int $categoryid
     * @param int $unitid
     * @param bool $redact Hide learner names (in results and validation reports; supporting documents of validations
     *     are then left out, as they can't be redacted)
     * @return array [zip path, filename, files (count)]
     */
    public static function build_unit_pack(int $categoryid, int $unitid, bool $redact): array {
        global $USER;
        \core_php_time_limit::raise(0);
        raise_memory_limit(MEMORY_HUGE);
        $str = fn($k, $a = null) => terms::str($k, $a);
        $rows = self::units($categoryid, null, [$unitid]);
        if (!isset($rows[$unitid])) {
            throw new \moodle_exception('invalidrecord', 'error', '', 'competency');
        }
        $row = $rows[$unitid];
        $label = $row->unit->label;
        $files = [];
        $listed = [];
        $add = function (string $folder, string $name, string $content, string $what) use (&$files, &$listed) {
            $path = ($folder !== '' ? clean_filename($folder) . '/' : '') . clean_filename($name);
            $base = $path;
            $n = 2;
            while (isset($files[$path])) {
                $path = preg_replace('/(\.[a-z0-9]+)$/i', ' (' . $n++ . ')$1', $base);
            }
            $files[$path] = [$content];
            $listed[] = [$path, $what];
        };
        $csv = function (array $lines): string {
            $out = '';
            foreach ($lines as $line) {
                $out .= implode(',', array_map(fn($v) => '"' . str_replace('"', '""', (string) $v) . '"', $line)) . "\r\n";
            }
            return "\xEF\xBB\xBF" . $out;
        };

        // Mapping matrix, per course.
        foreach ($row->courseids as $courseid) {
            $course = get_course($courseid);
            $matrix = mapping_matrix::build($courseid, $unitid);
            $add(
                $str('cmfolder_mapping'),
                format_string($course->shortname) . ' - ' . $label . '.pdf',
                mapping_matrix::pdf($matrix, format_string($course->fullname)),
                $str('cmfile_mapping')
            );
        }
        // Assessment tools: the blank assessor guide.
        foreach ($row->cms as $cm) {
            if (!assessor_guide::supports($cm->modname)) {
                continue;
            }
            try {
                $guide = new assessor_guide($cm);
                $add($str('cmfolder_tools'), $guide->get_filename(), $guide->build_pdf(), $str('cmfile_tool'));
            } catch (\Throwable $e) {
                debugging('Evidence Reporter: an assessor guide could not be built: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        // Pre-use reviews and validations, with their supporting documents.
        foreach (self::validations($unitid, array_keys($row->cms)) as $v) {
            $pre = $v->type === validation::TYPE_PRE;
            $folder = $str($pre ? 'cmfolder_preuse' : 'cmfolder_validations');
            $report = new validation_report($v, $pre ? false : $redact);
            try {
                $pdf = $report->build_pdf();
            } catch (\Throwable $e) {
                debugging('Evidence Reporter: a validation report could not be built: ' . $e->getMessage(), DEBUG_DEVELOPER);
                continue;
            }
            $add($folder, $report->get_filename(), $pdf, $str($pre ? 'cmfile_preuse' : 'cmfile_validation'));
            if ($pre || !$redact) {
                $docfolder = $folder . '/' . validation_documents::folder_for($report->get_filename());
                foreach (validation_documents::get((int) $v->id) as $doc) {
                    $add($docfolder, $doc->get_filename(), $doc->get_content(), $str('cmfile_document'));
                }
            }
        }
        // Validation schedule line.
        $add('', $str('cmfile_schedulename') . '.csv', $csv([
            [$str('scheduleunit'), get_string('courses'), $str('schedulelast'), $str('scheduledisagree'),
                $str('scheduletools'), $str('schedulenotreviewed'), $str('schedulerisk'), $str('scheduledue'),
                $str('schedulestatus')],
            [$label, implode(', ', $row->courses), $row->lastvalidated ? dates::date($row->lastvalidated) : '',
                $row->disagreements, $row->tools, $row->toolsnotreviewed,
                $row->risk ? $str('schedulerisk_' . $row->risk) : $str('schedulenotrated'),
                $row->due ? dates::date($row->due) : '', $str('schedulestatus_' . $row->status)],
        ]), $str('cmfile_schedule'));
        // Assessors and their credentials.
        $lines = [[get_string('fullnameuser'), get_string('email'), $str('cmcredentials'), $str('cmcredentialstatus')]];
        foreach ($row->assessors as $userid => $status) {
            $user = \core_user::get_user($userid);
            if (!$user || $user->deleted) {
                continue;
            }
            $lines[] = [fullname($user), $user->email, credentials::plain($userid, time()),
                $status ? $str('cmcredstatus_' . $status) : $str('cmcredstatus_none')];
        }
        $add('', $str('cmfile_assessorsname') . '.csv', $csv($lines), $str('cmfile_assessors'));
        // Improvement actions about the unit (open and closed).
        $all = self::unit_improvements(improvements::get_all(), $unitid, $row->courseids, array_keys($row->cms));
        $lines = [[$str('cisource'), $str('cifinding'), $str('cmaction'), $str('cmdue'), get_string('status')]];
        foreach ($all as $item) {
            $lines[] = [$item->sourcelabel, $item->finding, $item->action, $item->duedate ? dates::date($item->duedate) : '',
                $item->overdue ? $str('cmoverdue') : $str('cmstatus_' . $item->status)];
        }
        $add('', $str('cmfile_improvementsname') . '.csv', $csv($lines), $str('cmfile_improvements'));
        // Appeals about the unit.
        $lines = [[$str('appeallodged'), get_string('fullnameuser'), $str('appealsubject'), $str('appealdecision'),
            get_string('status'), $str('appealdue'), $str('appealdecided'), $str('appealdaystaken')]];
        $n = 0;
        foreach ($row->appeals as $appeal) {
            $n++;
            $learner = \core_user::get_user($appeal->userid);
            $name = $redact ? $str('cmlearnern', $n) : ($learner ? fullname($learner) : '');
            $lines[] = [dates::date((int) $appeal->timelodged), $name,
                appeals::subject($appeal), (string) $appeal->decision, appeals::status_text($appeal),
                dates::date((int) $appeal->duedate), $appeal->timedecided ? dates::date((int) $appeal->timedecided) : '',
                (string) appeals::days_taken($appeal)];
        }
        $add('', $str('cmfile_appealsname') . '.csv', $csv($lines), $str('cmfile_appeals'));
        // Learners' results.
        $lines = [[get_string('fullnameuser'), get_string('idnumber'), get_string('courses'), get_string('status')]];
        $n = 0;
        foreach (self::learner_statuses($row) as $learner) {
            $n++;
            $lines[] = [$redact ? $str('cmlearnern', $n) : fullname($learner->user), $redact ? '' : $learner->user->idnumber,
                implode(', ', array_map(fn($id) => format_string(get_course($id)->shortname), $learner->courseids)),
                $str('cmls_' . $learner->status)];
        }
        $add('', $str('cmfile_learnersname') . '.csv', $csv($lines), $str('cmfile_learners'));

        // The index: the unit's checks and every file.
        $checks = '';
        foreach (self::checks($row) as $check) {
            $checks .= '<tr><td>' . s($check['label']) . '</td><td>' . s($check['value']) . '</td><td class="' . $check['level']
                . '">' . s($str('cmlevel_' . $check['level'])) . '</td></tr>';
        }
        $list = '';
        foreach ($listed as [$path, $what]) {
            $list .= '<tr><td><a href="' . s(str_replace(' ', '%20', $path)) . '">' . s($path) . '</a></td><td>' . s($what)
                . '</td></tr>';
        }
        $title = $str('cmpacktitle', $label);
        $index = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . s($title) . '</title><style>'
            . 'body{font-family:Arial,sans-serif;margin:2em;max-width:60em}table{border-collapse:collapse;width:100%;'
            . 'margin-bottom:2em}td,th{border:1px solid #ccc;padding:.4em;text-align:left}.red{background:#f8d7da}'
            . '.amber{background:#fff3cd}.green{background:#d1e7dd}</style></head><body><h1>' . s($title) . '</h1><p>'
            . s($str('cmpackmade', (object) ['who' => fullname($USER), 'when' => dates::datetime(time())])) . '</p><p>'
            . s(implode(', ', $row->courses)) . '</p><h2>' . s($str('cmchecks')) . '</h2><table><tr><th>'
            . s($str('cmcheck')) . '</th><th>' . s($str('cmfinding')) . '</th><th>' . s($str('cmlevel')) . '</th></tr>'
            . $checks . '</table><h2>' . s($str('cmfiles')) . '</h2><table><tr><th>' . s($str('cmfile')) . '</th><th>'
            . s($str('cmwhat')) . '</th></tr>' . $list . '</table><p>' . s($str('cmpacklearnersnote')) . '</p></body></html>';
        $files = ['index.html' => [$index]] + $files;

        $filename = clean_filename($title . ' ' . date('Y-m-d') . '.zip');
        $zippath = make_request_directory() . '/' . $filename;
        (new \zip_packer())->archive_to_pathname($files, $zippath);
        exports::log(exports::TYPE_UNIT, $zippath, $filename, ['description' => $title,
            'learners' => count($row->learners), 'redactname' => $redact, 'manifest' => $index]);
        return [$zippath, $filename, count($files)];
    }

    /**
     * The checks shown for a unit, on its page and in its audit pack.
     *
     * @param stdClass $row From {@see units()}
     * @return array[] label, value, level
     */
    public static function checks(stdClass $row): array {
        $str = fn($k, $a = null) => terms::str($k, $a);
        $checks = [];
        $checks[] = ['label' => $str('cmcheck_tools'), 'value' => $str('cmvalue_tools', (object) ['tools' => $row->tools,
            'notreviewed' => $row->toolsnotreviewed, 'changed' => $row->toolschanged]),
            'level' => !$row->tools || $row->toolsnotreviewed ? self::RED : ($row->toolschanged ? self::AMBER : self::GREEN)];
        $checks[] = ['label' => $str('cmcheck_mapping'), 'value' => $row->gaps ? $str('cmreason_gaps', $row->gaps)
            : $str('cmvalue_nogaps'), 'level' => $row->gaps ? self::RED : self::GREEN];
        $checks[] = ['label' => $str('cmcheck_validation'), 'value' => $str('schedulestatus_' . $row->status)
            . ($row->lastvalidated ? ' · ' . $str('cmvalue_last', dates::date($row->lastvalidated)) : '')
            . ($row->due ? ' · ' . $str('cmvalue_due', dates::date($row->due)) : '')
            . (empty($row->notindependent) ? '' : ' · ' . get_string('cmreason_notindependent', 'report_evidencereporter')),
            'level' => $row->status === 'overdue' ? self::RED
                : ($row->status === 'ok' && empty($row->notindependent) ? self::GREEN : self::AMBER)];
        $credentialed = array_filter($row->assessors, fn($s) => $s !== null);
        $checks[] = ['label' => $str('cmcheck_credentials'), 'value' => $credentialed
            ? $str('cmvalue_credentials', (object) ['assessors' => count($row->assessors), 'issues' => $row->credentialissues])
            : $str('cmvalue_nocredentials', count($row->assessors)),
            'level' => $row->credentialissues ? self::RED : ($credentialed ? self::GREEN : self::AMBER)];
        $checks[] = ['label' => $str('cmcheck_improvements'), 'value' => $str('cmvalue_improvements', (object) [
            'open' => count($row->improvements), 'overdue' => $row->overdueactions]),
            'level' => $row->overdueactions ? self::RED : ($row->improvements ? self::AMBER : self::GREEN)];
        $counts = $row->appealcounts ?? (object) ['total' => 0, 'open' => 0, 'overdue' => 0];
        $checks[] = ['label' => $str('cmcheck_appeals'), 'value' => $str('cmvalue_appeals', $counts),
            'level' => $counts->overdue ? self::RED : ($counts->open ? self::AMBER : self::GREEN)];
        $checks[] = ['label' => $str('cmcheck_learners'), 'value' => $str('cmvalue_learners', (object) [
            'learners' => count($row->learners), 'competent' => $row->competent]), 'level' => self::GREEN];
        return $checks;
    }

    /**
     * Queue evidence packs for a unit's learners, as a bulk download (one part per 200 learners). They appear on the
     * bulk downloads page when ready.
     *
     * @param int $categoryid
     * @param int $unitid
     * @param int[] $userids
     * @param bool $includefeedback
     * @param bool $redact Hide learner names and usernames
     * @return int Parts queued
     */
    public static function queue_learner_packs(
        int $categoryid,
        int $unitid,
        array $userids,
        bool $includefeedback,
        bool $redact
    ): int {
        global $USER;
        $userids = array_values(array_map('intval', $userids));
        $chunks = $userids ? array_chunk($userids, bulk::MAX_LEARNERS) : [];
        $requested = time();
        foreach ($chunks as $i => $chunk) {
            $task = new \report_evidencereporter\task\bulk_download();
            $task->set_userid((int) $USER->id);
            $task->set_custom_data([
                'sourcetype' => 'category',
                'sourceid' => $categoryid,
                'subcategories' => true,
                'frameworkid' => 0,
                'competencyid' => $unitid,
                'mode' => bulk::MODE_PACKS,
                'includefeedback' => $includefeedback,
                'redactname' => $redact,
                'redactusername' => $redact,
                'redactstaff' => false,
                'groupfilter' => '',
                'userids' => $chunk,
                'part' => $i + 1,
                'parts' => count($chunks),
                'first' => $i * bulk::MAX_LEARNERS + 1,
                'total' => count($userids),
                'requested' => $requested,
            ]);
            \core\task\manager::queue_adhoc_task($task);
        }
        return count($chunks);
    }
}
