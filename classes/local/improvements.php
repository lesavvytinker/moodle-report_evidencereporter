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
 * Continuous improvement register (Outcome Standard 4.4): every improvement in one place, from wherever it was found.
 * Improvements raised from learner feedback on assessments, complaints, industry, staff, internal audits and so on are
 * kept here; actions agreed in validations and pre-use reviews are read live from the validation log, so they're
 * recorded once. Each is closed with what was done, then reviewed for whether it worked.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class improvements {
    /** @var string Improvements raised in the register. */
    public const TABLE = 'report_evidencereporter_ci';

    /** @var string Capability to keep the register. */
    public const CAPABILITY = 'report/evidencereporter:improvements';

    /** @var string[] Where an improvement raised in the register came from. */
    public const SOURCES = ['feedback', 'complaint', 'industry', 'staff', 'audit', 'other'];

    /** @var string[] Whether an action worked. */
    public const EFFECTIVE = ['yes', 'no', 'tooearly'];

    /**
     * Raise an improvement.
     *
     * @param stdClass $data source, courseid, cmid, finding, action, ownerid, duedate
     * @return int
     */
    public static function create(stdClass $data): int {
        global $DB, $USER;
        $source = in_array($data->source ?? '', self::SOURCES, true) ? $data->source : 'other';
        $now = time();
        $id = (int) $DB->insert_record(self::TABLE, (object) [
            'source' => $source,
            'courseid' => (int) ($data->courseid ?? 0),
            'cmid' => (int) ($data->cmid ?? 0),
            'finding' => trim((string) $data->finding),
            'action' => trim((string) ($data->action ?? '')),
            'ownerid' => (int) ($data->ownerid ?? 0),
            'duedate' => (int) ($data->duedate ?? 0),
            'status' => 'open',
            'closednote' => '',
            'closedby' => 0,
            'timeclosed' => 0,
            'effective' => null,
            'effectivenote' => null,
            'reviewedby' => 0,
            'timereviewed' => 0,
            'createdby' => (int) $USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        if (!empty($data->ownerid)) {
            notifications::action_assigned(
                'c' . $id,
                (int) $data->ownerid,
                trim((string) ($data->action ?? '')) ?: trim((string) $data->finding),
                (int) ($data->duedate ?? 0),
                get_string('ciregister', 'report_evidencereporter')
            );
        }
        return $id;
    }

    /**
     * Close an improvement with what was done. Keys: "c" plus the register ID, or "v" plus a validation finding ID.
     *
     * @param string $key
     * @param string $note
     */
    public static function close(string $key, string $note): void {
        global $DB, $USER;
        [$table, $id] = self::split($key);
        if ($table === validation::FINDINGS) {
            validation::close_action($id, $note);
            return;
        }
        $DB->update_record(self::TABLE, (object) ['id' => $id, 'status' => 'closed', 'closednote' => trim($note),
            'closedby' => (int) $USER->id, 'timeclosed' => time(), 'timemodified' => time()]);
    }

    /**
     * Record whether a closed improvement worked.
     *
     * @param string $key
     * @param string $effective One of EFFECTIVE
     * @param string $note How that was judged
     */
    public static function review(string $key, string $effective, string $note): void {
        global $DB, $USER;
        if (!in_array($effective, self::EFFECTIVE, true)) {
            throw new \coding_exception('Unknown effectiveness ' . $effective);
        }
        [$table, $id] = self::split($key);
        $DB->update_record($table, (object) ['id' => $id, 'effective' => $effective, 'effectivenote' => trim($note),
            'reviewedby' => (int) $USER->id, 'timereviewed' => time(), 'timemodified' => time()]);
    }

    /**
     * The table and ID behind a key.
     *
     * @param string $key
     * @return array [table, id]
     */
    private static function split(string $key): array {
        $id = (int) substr($key, 1);
        if (str_starts_with($key, 'v')) {
            return [validation::FINDINGS, $id];
        }
        if (str_starts_with($key, 'c')) {
            return [self::TABLE, $id];
        }
        throw new \coding_exception('Unknown improvement ' . $key);
    }

    /**
     * Every improvement: raised in the register, and agreed in validations and pre-use reviews (improvements only, not
     * strengths), newest first.
     *
     * @param int|null $now
     * @return stdClass[] key, source, sourcelabel, sourceurl, raised, finding, action, ownerid, duedate, status, overdue,
     *     closednote, closedby, timeclosed, effective, effectivenote, reviewedby, timereviewed, context (what it's about),
     *     courseid, cmid, validationid (what it's linked to, 0 when nothing)
     */
    public static function get_all(?int $now = null): array {
        global $DB;
        $now = $now ?? time();
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $items = [];
        foreach ($DB->get_records(self::TABLE) as $r) {
            $items[] = self::item(
                'c' . $r->id,
                $r,
                $r->source,
                $str('cisource_' . $r->source),
                null,
                self::context_label((int) $r->courseid, (int) $r->cmid),
                $now
            );
        }
        $sql = "SELECT f.*, v.name AS validationname, v.type AS validationtype, v.cmid AS vcmid, v.status AS vstatus
                  FROM {" . validation::FINDINGS . "} f
                  JOIN {" . validation::TABLE . "} v ON v.id = f.validationid
                 WHERE f.type = :improvement";
        foreach ($DB->get_records_sql($sql, ['improvement' => 'improvement']) as $r) {
            $source = $r->validationtype === validation::TYPE_PRE ? 'preuse' : 'validation';
            $label = $str('cisource_' . $source) . ': ' . format_string($r->validationname)
                . ($r->vstatus === validation::FINAL ? '' : ' (' . $str('validationstatus_draft') . ')');
            $items[] = self::item(
                'v' . $r->id,
                $r,
                $source,
                $label,
                new \moodle_url('/report/evidencereporter/validation.php', ['id' => $r->validationid]),
                $r->vcmid ? self::context_label(0, (int) $r->vcmid) : '',
                $now
            );
        }
        usort($items, fn($a, $b) => [$b->raised, $b->key] <=> [$a->raised, $a->key]);
        return $items;
    }

    /**
     * One register line.
     *
     * @param string $key
     * @param stdClass $r Register or validation finding record
     * @param string $source
     * @param string $label
     * @param \moodle_url|null $url
     * @param string $context
     * @param int $now
     * @return stdClass
     */
    private static function item(
        string $key,
        stdClass $r,
        string $source,
        string $label,
        ?\moodle_url $url,
        string $context,
        int $now
    ): stdClass {
        $closed = $r->status === 'closed';
        return (object) [
            'key' => $key,
            'source' => $source,
            'sourcelabel' => $label,
            'sourceurl' => $url,
            'raised' => (int) $r->timecreated,
            'finding' => (string) $r->finding,
            'action' => (string) $r->action,
            'ownerid' => (int) $r->ownerid,
            'duedate' => (int) $r->duedate,
            'status' => $closed ? 'closed' : 'open',
            'overdue' => !$closed && $r->duedate && (int) $r->duedate < $now,
            'closednote' => (string) $r->closednote,
            'closedby' => (int) $r->closedby,
            'timeclosed' => (int) $r->timeclosed,
            'effective' => $r->effective ?? null,
            'effectivenote' => (string) ($r->effectivenote ?? ''),
            'reviewedby' => (int) ($r->reviewedby ?? 0),
            'timereviewed' => (int) ($r->timereviewed ?? 0),
            'context' => $context,
            'courseid' => (int) ($r->courseid ?? 0),
            'cmid' => (int) ($r->cmid ?? ($r->vcmid ?? 0)),
            'validationid' => (int) ($r->validationid ?? 0),
        ];
    }

    /**
     * What an improvement is about: the assessment and course, or the course.
     *
     * @param int $courseid
     * @param int $cmid
     * @return string
     */
    public static function context_label(int $courseid, int $cmid): string {
        global $DB;
        if ($cmid) {
            $courseid = (int) $DB->get_field('course_modules', 'course', ['id' => $cmid]);
            if ($courseid) {
                $cms = get_fast_modinfo($courseid)->get_cms();
                if (isset($cms[$cmid])) {
                    return $cms[$cmid]->get_formatted_name() . ' — ' . format_string($cms[$cmid]->get_course()->shortname);
                }
            }
            return '';
        }
        if ($courseid && ($shortname = $DB->get_field('course', 'shortname', ['id' => $courseid]))) {
            return format_string($shortname);
        }
        return '';
    }

    /**
     * Filter register lines.
     *
     * @param stdClass[] $items
     * @param string $status '', open, overdue, closed or toreview (closed, effectiveness not yet reviewed)
     * @param string $source '' or a source
     * @return stdClass[]
     */
    public static function filter(array $items, string $status, string $source): array {
        return array_values(array_filter($items, function ($i) use ($status, $source) {
            if ($source !== '' && $i->source !== $source) {
                return false;
            }
            return match ($status) {
                'open' => $i->status === 'open',
                'overdue' => $i->overdue,
                'closed' => $i->status === 'closed',
                'toreview' => $i->status === 'closed'
                    && ($i->effective === null || $i->effective === '' || $i->effective === 'tooearly'),
                default => true,
            };
        }));
    }

    /**
     * Totals for the register.
     *
     * @param stdClass[] $items
     * @return array open, overdue, closed, toreview, effective, noteffective
     */
    public static function totals(array $items): array {
        return [
            'open' => count(self::filter($items, 'open', '')),
            'overdue' => count(self::filter($items, 'overdue', '')),
            'closed' => count(self::filter($items, 'closed', '')),
            'toreview' => count(self::filter($items, 'toreview', '')),
            'effective' => count(array_filter($items, fn($i) => $i->effective === 'yes')),
            'noteffective' => count(array_filter($items, fn($i) => $i->effective === 'no')),
        ];
    }
}
