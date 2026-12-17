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

use core_competency\api;
use core_competency\competency_framework;
use stdClass;

/**
 * Add competencies to an existing framework from a framework CSV (the Import competency framework format).
 *
 * Moodle's own import always makes a new framework. Once a framework is linked to courses, activities and learning plan
 * templates it can't be replaced, so a new elective or a training package update needs adding in place. Competencies are
 * matched by ID number: those already in the framework are left exactly as they are (never changed, moved or deleted);
 * the rest are added under their parent, which can be in the framework already or added from the same file.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class framework_additions {
    /** @var string Added. */
    public const ADD = 'add';
    /** @var string Already in the framework, the same. */
    public const SAME = 'same';
    /** @var string Already in the framework, with a different name or parent: left as it is. */
    public const DIFFERENT = 'different';
    /** @var string Can't be added. */
    public const ERROR = 'error';

    /** @var int Longest short name Moodle keeps. */
    private const MAXNAME = 100;

    /**
     * Frameworks the current user can add competencies to.
     *
     * @return array id => "Short name (ID number)"
     */
    public static function frameworks(): array {
        $options = [];
        try {
            $frameworks = api::list_frameworks('shortname', 'ASC', 0, 0, \context_system::instance(), 'children');
        } catch (\required_capability_exception $e) {
            return [];
        }
        foreach ($frameworks as $framework) {
            if (has_capability('moodle/competency:competencymanage', $framework->get_context())) {
                $options[$framework->get('id')] = format_string(
                    $framework->get('shortname'),
                    true,
                    ['context' => $framework->get_context()]
                ) . ' (' . $framework->get('idnumber') . ')';
            }
        }
        return $options;
    }

    /**
     * What importing the file would do.
     *
     * @param string $content The CSV
     * @param int $frameworkid
     * @return stdClass errors (problems with the whole file), rows (line, idnumber, shortname, parent, status, note),
     *         counts (status => number)
     */
    public static function preview(string $content, int $frameworkid): stdClass {
        global $DB;
        $framework = new competency_framework($frameworkid);
        $result = (object) ['errors' => [], 'rows' => [], 'counts' => [self::ADD => 0, self::SAME => 0,
            self::DIFFERENT => 0, self::ERROR => 0]];
        $str = fn($key, $a = null) => get_string('fwadd_' . $key, 'report_evidencereporter', $a);

        $lines = findings_import::read_csv($content);
        $header = array_map(fn($h) => \core_text::strtolower(trim((string) $h)), array_shift($lines) ?? []);
        $col = [];
        foreach (
            ['parent' => 'parent id number', 'idnumber' => 'id number', 'shortname' => 'short name',
            'description' => 'description', 'format' => 'description format', 'isframework' => 'is framework'] as $key => $name
        ) {
            $index = array_search($name, $header, true);
            $col[$key] = $index === false ? null : $index;
        }
        foreach (['parent', 'idnumber', 'shortname'] as $key) {
            if ($col[$key] === null) {
                $result->errors[] = $str('missingcolumn', ['parent' => 'Parent ID number', 'idnumber' => 'ID number',
                    'shortname' => 'Short name'][$key]);
            }
        }
        if ($result->errors) {
            return $result;
        }
        $cell = fn(array $line, ?int $index) => $index === null ? '' : trim((string) ($line[$index] ?? ''));

        // What the framework already has: ID number => id, short name and parent ID number.
        $existing = [];
        $records = $DB->get_records(
            'competency',
            ['competencyframeworkid' => $frameworkid],
            '',
            'id, idnumber, shortname, parentid'
        );
        $idnumbers = array_map(fn($r) => (string) $r->idnumber, $records);
        foreach ($records as $record) {
            $existing[(string) $record->idnumber] = (object) ['id' => (int) $record->id, 'shortname' => $record->shortname,
                'parent' => $record->parentid ? ($idnumbers[$record->parentid] ?? '') : ''];
        }

        $seen = [];
        $rows = [];
        $byidnumber = [];
        foreach ($lines as $i => $line) {
            if (!array_filter($line, fn($v) => trim((string) $v) !== '')) {
                continue;
            }
            $row = (object) ['line' => $i + 2, 'idnumber' => $cell($line, $col['idnumber']),
                'shortname' => $cell($line, $col['shortname']), 'parent' => $cell($line, $col['parent']),
                'description' => $col['description'] === null ? '' : (string) ($line[$col['description']] ?? ''),
                'format' => (int) ($cell($line, $col['format']) ?: FORMAT_HTML), 'status' => self::ADD, 'note' => ''];
            if ($cell($line, $col['isframework']) === '1') {
                if ($row->idnumber !== $framework->get('idnumber')) {
                    $result->errors[] = $str('otherframework', (object) ['file' => $row->idnumber,
                        'chosen' => $framework->get('idnumber')]);
                }
                continue;
            }
            if ($row->idnumber === '' || $row->shortname === '') {
                [$row->status, $row->note] = [self::ERROR, $str('noidnumber')];
            } else if (isset($seen[$row->idnumber])) {
                [$row->status, $row->note] = [self::ERROR, $str('duplicate', $seen[$row->idnumber])];
            } else if (isset($existing[$row->idnumber])) {
                $have = $existing[$row->idnumber];
                $notes = [];
                if (trim($have->shortname) !== $row->shortname) {
                    $notes[] = $str('differentname', $have->shortname);
                }
                if ($have->parent !== $row->parent) {
                    $notes[] = $str('differentparent', $have->parent !== '' ? $have->parent : $str('toplevel'));
                }
                [$row->status, $row->note] = $notes ? [self::DIFFERENT, implode(' ', $notes)] : [self::SAME, ''];
            } else if (\core_text::strlen($row->shortname) > self::MAXNAME) {
                [$row->status, $row->note] = [self::ERROR, $str('toolong', self::MAXNAME)];
            }
            if (!isset($seen[$row->idnumber])) {
                $seen[$row->idnumber] = $row->line;
                $byidnumber[$row->idnumber] = $row;
            }
            $rows[] = $row;
        }

        // A new competency needs a parent that's in the framework or added from the file.
        do {
            $changed = false;
            foreach ($rows as $row) {
                if ($row->status !== self::ADD || $row->parent === '' || isset($existing[$row->parent])) {
                    continue;
                }
                $parent = $byidnumber[$row->parent] ?? null;
                if (!$parent) {
                    [$row->status, $row->note] = [self::ERROR, $str('noparent', $row->parent)];
                    $changed = true;
                } else if ($parent->status === self::ERROR) {
                    [$row->status, $row->note] = [self::ERROR, $str('parenterror', $row->parent)];
                    $changed = true;
                }
            }
        } while ($changed);

        foreach ($rows as $row) {
            $result->counts[$row->status]++;
        }
        $result->rows = $rows;
        return $result;
    }

    /**
     * Add the new competencies. Rows that can't be added are skipped; nothing already in the framework changes.
     *
     * @param string $content The CSV
     * @param int $frameworkid
     * @return int Number added
     */
    public static function apply(string $content, int $frameworkid): int {
        global $DB;
        $preview = self::preview($content, $frameworkid);
        if ($preview->errors) {
            throw new \moodle_exception('fwadd_cantimport', 'report_evidencereporter');
        }
        $ids = $DB->get_records_menu('competency', ['competencyframeworkid' => $frameworkid], '', 'idnumber, id');
        $todo = array_filter($preview->rows, fn($row) => $row->status === self::ADD);
        $added = 0;
        $transaction = $DB->start_delegated_transaction();
        // Parents first, whatever order the file is in; siblings keep the file's order.
        while ($todo) {
            $progress = false;
            foreach ($todo as $key => $row) {
                if ($row->parent !== '' && !isset($ids[$row->parent])) {
                    continue;
                }
                $competency = api::create_competency((object) [
                    'competencyframeworkid' => $frameworkid,
                    'parentid' => $row->parent !== '' ? (int) $ids[$row->parent] : 0,
                    'idnumber' => $row->idnumber,
                    'shortname' => $row->shortname,
                    'description' => $row->description,
                    'descriptionformat' => $row->format,
                ]);
                $ids[$row->idnumber] = $competency->get('id');
                unset($todo[$key]);
                $added++;
                $progress = true;
            }
            if (!$progress) {
                break;
            }
        }
        $transaction->allow_commit();
        return $added;
    }
}
