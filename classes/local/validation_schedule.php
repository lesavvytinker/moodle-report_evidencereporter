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

use stdClass;

/**
 * Master validation schedule (Outcome Standard 1.5): one row per unit delivered in a category, with the data that bears
 * on its validation risk shown first (last validation and its disagreements, tools without a current pre-use review,
 * tools new or changed since, Not satisfactory rate), the manager's risk rating beside it, and when the unit is next
 * due: one, two or five years (settings) after its last finalised validation, never more than five.
 *
 * Every rating is kept (who, when, why); the latest is current.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_schedule {
    /** @var string Risk ratings (every rating, the latest is current). */
    public const TABLE = 'report_evidencereporter_vrisk';

    /** @var string[] Risk levels, highest first. */
    public const RISKS = ['high', 'medium', 'low'];

    /** @var int[] Default years between validations, by risk. */
    public const DEFAULT_YEARS = ['high' => 1, 'medium' => 2, 'low' => 5];

    /** @var int The longest time between validations the Standards allow, in years. */
    public const MAX_YEARS = 5;

    /** @var int Days ahead that count as due soon. */
    public const DUE_SOON_DAYS = 90;

    /** @var int Days of results the Not satisfactory rate looks back over. */
    public const RESULTS_DAYS = 365;

    /**
     * Years between validations for a risk level (settings, at most five).
     *
     * @param string|null $risk Null when not rated: the longest allowed
     * @return int
     */
    public static function years(?string $risk): int {
        if ($risk === null || !isset(self::DEFAULT_YEARS[$risk])) {
            return self::MAX_YEARS;
        }
        $value = (int) get_config('report_evidencereporter', 'validationyears' . $risk);
        $years = $value > 0 ? $value : self::DEFAULT_YEARS[$risk];
        return min($years, self::MAX_YEARS);
    }

    /**
     * Rate a unit's validation risk.
     *
     * @param int $unitid
     * @param string $risk One of RISKS
     * @param string $notes Why
     * @return int The rating's ID
     */
    public static function rate(int $unitid, string $risk, string $notes): int {
        global $DB, $USER;
        if (!in_array($risk, self::RISKS, true)) {
            throw new \coding_exception('Unknown risk ' . $risk);
        }
        return (int) $DB->insert_record(self::TABLE, (object) ['competencyid' => $unitid, 'risk' => $risk,
            'notes' => trim($notes), 'userid' => (int) $USER->id, 'timecreated' => time()]);
    }

    /**
     * The current rating of each unit.
     *
     * @param int[] $unitids
     * @return stdClass[] unitid => rating record
     */
    public static function current_ratings(array $unitids): array {
        global $DB;
        if (!$unitids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($unitids, SQL_PARAMS_NAMED, 'vru');
        $result = [];
        foreach ($DB->get_records_select(self::TABLE, "competencyid {$insql}", $params, 'timecreated, id') as $rating) {
            $result[(int) $rating->competencyid] = $rating;
        }
        return $result;
    }

    /**
     * A unit's ratings, newest first.
     *
     * @param int $unitid
     * @return stdClass[]
     */
    public static function history(int $unitid): array {
        global $DB;
        return array_values($DB->get_records(self::TABLE, ['competencyid' => $unitid], 'timecreated DESC, id DESC'));
    }

    /**
     * The units delivered by courses in a category and its subcategories, with the courses that deliver each.
     *
     * @param int $categoryid
     * @return stdClass[] unitid => (id, label, courseids int[])
     */
    public static function get_units(int $categoryid): array {
        static $cache = [];
        if (isset($cache[$categoryid]) && !(defined('PHPUNIT_TEST') && PHPUNIT_TEST)) {
            return $cache[$categoryid];
        }
        $category = \core_course_category::get($categoryid);
        $courseids = array_merge([], ...array_map(
            fn($c) => [(int) $c->id],
            $category->get_courses(['recursive' => true])
        ));
        $units = [];
        foreach ($courseids as $courseid) {
            foreach (marking::get_units($courseid) as $unit) {
                $units[$unit->id] ??= (object) ['id' => (int) $unit->id, 'label' => $unit->label, 'courseids' => []];
                $units[$unit->id]->courseids[] = $courseid;
            }
        }
        uasort($units, fn($a, $b) => strcmp($a->label, $b->label));
        $cache[$categoryid] = $units;
        return $units;
    }

    /**
     * The schedule for a category: a row per unit.
     *
     * @param int $categoryid
     * @param int|null $now
     * @param int[]|null $only Just these units (default every unit)
     * @return stdClass[] unitid => (unit, courses, lastvalidated, lastvalidationid, disagreements, tools, toolsnotreviewed,
     *     toolschanged, nsrate, graded, rating, risk, years, due, status: overdue, duesoon, ok, never)
     */
    public static function build(int $categoryid, ?int $now = null, ?array $only = null): array {
        global $DB;
        $now = $now ?? time();
        $units = self::get_units($categoryid);
        if ($only !== null) {
            $units = array_intersect_key($units, array_flip(array_map('intval', $only)));
        }
        if (!$units) {
            return [];
        }
        $unitids = array_keys($units);
        $ratings = self::current_ratings($unitids);

        // The latest finalised validation (after assessment) whose sample has each unit, and its disagreements.
        [$insql, $params] = $DB->get_in_or_equal($unitids, SQL_PARAMS_NAMED, 'vsu');
        $validated = [];
        $sql = "SELECT si.id, si.competencyid, v.id AS validationid, v.timefinalised, vj.judgement
                  FROM {" . sampling::ITEMS . "} si
                  JOIN {" . validation::TABLE . "} v ON v.sampleid = si.sampleid AND v.type = :post AND v.status = :final
             LEFT JOIN {" . validation::JUDGEMENTS . "} vj ON vj.validationid = v.id AND vj.sitemid = si.id
                 WHERE si.competencyid {$insql} AND si.removed = 0";
        foreach ($DB->get_recordset_sql($sql, $params + ['post' => validation::TYPE_POST, 'final' => validation::FINAL]) as $r) {
            $unitid = (int) $r->competencyid;
            $current = $validated[$unitid] ?? null;
            if (!$current || (int) $r->timefinalised > $current->time) {
                $validated[$unitid] = (object) ['time' => (int) $r->timefinalised, 'id' => (int) $r->validationid,
                    'disagree' => 0];
                $current = $validated[$unitid];
            }
            if ((int) $r->validationid === $current->id && $r->judgement === 'disagree') {
                $current->disagree++;
            }
        }

        $rows = [];
        foreach ($units as $unitid => $unit) {
            $last = $validated[$unitid] ?? null;
            // The unit's tools in its courses, their pre-use review, and whether they're new or changed since.
            $tools = 0;
            $notreviewed = 0;
            $changed = 0;
            $cms = [];
            foreach ($unit->courseids as $courseid) {
                foreach (marking::get_assessments($courseid, [$unitid]) as $cmid => $assessment) {
                    $tools++;
                    $cms[$cmid] = $assessment->cm;
                    if (validation::tool_status((int) $cmid)->status !== 'reviewed') {
                        $notreviewed++;
                    }
                    $detailstime = (int) tool_details::get((int) $cmid)->timemodified;
                    if ($last && max((int) $assessment->cm->added, $detailstime) > $last->time) {
                        $changed++;
                    }
                }
            }
            [$graded, $ns] = self::results($cms, $now - self::RESULTS_DAYS * DAYSECS);
            $rating = $ratings[$unitid] ?? null;
            $risk = $rating ? $rating->risk : null;
            $years = self::years($risk);
            $due = $last ? strtotime('+' . $years . ' years', $last->time) : null;
            if (!$last) {
                $status = 'never';
            } else if ($due < $now) {
                $status = 'overdue';
            } else if ($due < $now + self::DUE_SOON_DAYS * DAYSECS) {
                $status = 'duesoon';
            } else {
                $status = 'ok';
            }
            $rows[$unitid] = (object) [
                'unit' => $unit,
                'courses' => array_map(fn($id) => format_string(get_course($id)->shortname), $unit->courseids),
                'lastvalidated' => $last ? $last->time : 0,
                'lastvalidationid' => $last ? $last->id : 0,
                'disagreements' => $last ? $last->disagree : 0,
                'tools' => $tools,
                'toolsnotreviewed' => $notreviewed,
                'toolschanged' => $changed,
                'graded' => $graded,
                'nsrate' => $graded ? (int) round(100 * $ns / $graded) : null,
                'rating' => $rating,
                'risk' => $risk,
                'years' => $years,
                'due' => $due,
                'status' => $status,
            ];
        }
        return $rows;
    }

    /**
     * Results at the tools since a date: how many were graded, and how many were below the pass mark.
     *
     * @param \cm_info[] $cms
     * @param int $since
     * @return int[] [graded, not satisfactory]
     */
    public static function results(array $cms, int $since): array {
        global $DB;
        $graded = 0;
        $ns = 0;
        foreach ($cms as $cm) {
            $item = $DB->get_record('grade_items', ['itemtype' => 'mod', 'itemmodule' => $cm->modname,
                'iteminstance' => $cm->instance, 'courseid' => $cm->course, 'itemnumber' => 0], 'id, gradepass');
            if (!$item || (float) $item->gradepass <= 0) {
                continue;
            }
            $row = $DB->get_record_sql(
                "SELECT COUNT(1) AS graded,
                        SUM(CASE WHEN gg.finalgrade < :pass THEN 1 ELSE 0 END) AS ns
                   FROM {grade_grades} gg
                  WHERE gg.itemid = :itemid AND gg.finalgrade IS NOT NULL AND gg.timemodified >= :since",
                ['pass' => (float) $item->gradepass, 'itemid' => $item->id, 'since' => $since]
            );
            $graded += (int) $row->graded;
            $ns += (int) $row->ns;
        }
        return [$graded, $ns];
    }

    /**
     * Order rows for the schedule: never validated and overdue first, then by due date.
     *
     * @param stdClass[] $rows
     * @return stdClass[]
     */
    public static function sort(array $rows): array {
        $rank = ['never' => 0, 'overdue' => 1, 'duesoon' => 2, 'ok' => 3];
        uasort($rows, fn($a, $b) => [$rank[$a->status], $a->due ?? 0, $a->unit->label]
            <=> [$rank[$b->status], $b->due ?? 0, $b->unit->label]);
        return $rows;
    }
}
