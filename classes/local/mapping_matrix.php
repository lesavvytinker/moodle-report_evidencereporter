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
 * Mapping matrix: for a unit delivered in a course, every element, criterion (and any performance or knowledge evidence
 * set up as competencies) down the side, every assessment task across the top, and where each is assessed. Built from
 * the competency links on each activity (and, with Question competencies, on each quiz question), so nothing extra
 * needs typing in. Rows nobody assesses are flagged as gaps.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mapping_matrix {
    /** @var string Linked to this competency directly. */
    public const DIRECT = 'direct';
    /** @var string Linked to the unit (or a level above this one) only. */
    public const INHERITED = 'inherited';

    /**
     * Whether the current user may see a course's mapping matrices: course builders and assessors.
     *
     * @param \context_course $context
     * @return bool
     */
    public static function can_view(\context_course $context): bool {
        return has_any_capability(['moodle/course:manageactivities', 'report/evidencereporter:marking'], $context);
    }

    /**
     * Build the matrix for a unit in a course.
     *
     * @param int $courseid
     * @param int $unitid
     * @return stdClass unit, rows (id, parentid, idnumber, name, depth, leaf, cells (cmid => DIRECT|INHERITED|null),
     *     questions (cmid => string[]), covered (bool: it or something under it is assessed), direct (int)),
     *     tasks (cmid, name, modname, version, instructions, conditions, url,
     *     hidden, parts (string[], an assignment's own tasks)), gaps (int)
     */
    public static function build(int $courseid, int $unitid): stdClass {
        global $DB;
        $unit = $DB->get_record('competency', ['id' => $unitid], '*', MUST_EXIST);
        $competencies = $DB->get_records_select(
            'competency',
            'id = :id OR ' . $DB->sql_like('path', ':path'),
            ['id' => $unitid, 'path' => '%/' . $unitid . '/%'],
            'path, sortorder, id',
            'id, idnumber, shortname, description, descriptionformat, path, parentid, sortorder'
        );
        $ordered = self::order($competencies, $unitid);
        $ids = array_map(fn($c) => (int) $c->id, $ordered);

        // Activities linked to the unit or anything under it.
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'mmc');
        $links = $DB->get_records_sql(
            "SELECT mc.id, mc.cmid, mc.competencyid
               FROM {competency_modulecomp} mc
               JOIN {course_modules} cm ON cm.id = mc.cmid
              WHERE cm.course = :courseid AND cm.deletioninprogress = 0 AND mc.competencyid {$insql}",
            ['courseid' => $courseid] + $params
        );
        $linked = [];
        foreach ($links as $link) {
            $linked[(int) $link->cmid][(int) $link->competencyid] = true;
        }

        // Quiz questions mapped to the competencies (Question competencies), by quiz.
        $questions = self::quiz_questions($courseid, $ids);
        // Checklist items mapped to the competencies, by checklist, shown the same way ("Item 3").
        foreach (checklist_mappings::for_matrix($courseid, $ids) as $cmid => $bycomp) {
            foreach ($bycomp as $competencyid => $labels) {
                $questions[$cmid][$competencyid] = array_merge($questions[$cmid][$competencyid] ?? [], $labels);
            }
        }
        // Assignments' tasks mapped to the competencies ("Task 2"), flagged where the task and the assignment's own
        // link don't match.
        $assignmenttasks = assignment_tasks::for_matrix($courseid, $ids);
        $tasklabels = [];
        foreach (array_unique(array_merge(array_keys($linked), array_keys($assignmenttasks))) as $cmid) {
            if (!$labels = array_column(assignment_tasks::get((int) $cmid), 'label')) {
                continue;
            }
            $tasklabels[$cmid] = $labels;
            $mapped = $assignmenttasks[$cmid] ?? [];
            foreach (array_keys($mapped + ($linked[$cmid] ?? [])) as $competencyid) {
                $text = implode(', ', $mapped[$competencyid] ?? []);
                if ($text === '') {
                    $text = get_string('mmnotask', 'report_evidencereporter');
                } else if (!isset($linked[$cmid][$competencyid])) {
                    $text = get_string('mmtasknotlinked', 'report_evidencereporter', $text);
                }
                $questions[$cmid][$competencyid] = [$text];
            }
        }
        foreach ($questions as $cmid => $bycomp) {
            $linked[$cmid] ??= [];
        }

        // Tasks, in course order.
        $modinfo = get_fast_modinfo($courseid);
        $tasks = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!isset($linked[(int) $cm->id])) {
                continue;
            }
            $details = tool_details::get((int) $cm->id);
            $tasks[(int) $cm->id] = (object) [
                'cmid' => (int) $cm->id,
                'name' => $cm->get_formatted_name(),
                'modname' => get_string('modulename', $cm->modname),
                'version' => (string) $details->toolversion,
                'instructions' => trim(html_to_text((string) ($details->instructions ?? ''), 0, false)),
                'conditions' => trim(html_to_text((string) ($details->conditions ?? ''), 0, false)),
                'url' => $cm->url ? $cm->url->out(false) : '',
                'hidden' => !$cm->visible,
                'parts' => $tasklabels[(int) $cm->id] ?? [],
            ];
        }

        $rows = [];
        $gaps = 0;
        $byid = [];
        foreach ($ordered as $c) {
            $byid[(int) $c->id] = $c;
        }
        $wordings = wording::listed($ordered, \context_system::instance(), get_string('seesubpoints', 'report_evidencereporter'));
        foreach ($ordered as $c) {
            $ancestors = array_map('intval', array_filter(explode('/', (string) $c->path)));
            $cells = [];
            $direct = 0;
            $covered = false;
            $qs = [];
            foreach ($tasks as $cmid => $task) {
                $state = null;
                if (isset($linked[$cmid][(int) $c->id]) || !empty($questions[$cmid][(int) $c->id])) {
                    $state = self::DIRECT;
                    $direct++;
                } else {
                    foreach ($ancestors as $ancestor) {
                        if (isset($linked[$cmid][$ancestor]) && isset($byid[$ancestor])) {
                            $state = self::INHERITED;
                            break;
                        }
                    }
                }
                $covered = $covered || $state !== null;
                $cells[$cmid] = $state;
                if (!empty($questions[$cmid][(int) $c->id])) {
                    $qs[$cmid] = $questions[$cmid][(int) $c->id];
                }
            }
            $rows[] = (object) [
                'id' => (int) $c->id,
                'parentid' => (int) $c->parentid,
                'idnumber' => (string) $c->idnumber,
                'name' => $wordings[(int) $c->id],
                'depth' => (int) $c->depth,
                'cells' => $cells,
                'questions' => $qs,
                'covered' => $covered,
                'direct' => $direct,
            ];
        }
        // A unit or element is assessed if anything under it is; gaps are counted on the lowest rows (criteria).
        $haschildren = [];
        foreach ($rows as $row) {
            $haschildren[$row->parentid] = true;
        }
        foreach (array_reverse($rows) as $row) {
            if ($row->covered) {
                foreach ($rows as $parent) {
                    if ($parent->id === $row->parentid) {
                        $parent->covered = true;
                    }
                }
            }
        }
        foreach ($rows as $row) {
            $row->leaf = empty($haschildren[$row->id]);
            if ($row->leaf && !$row->covered) {
                $gaps++;
            }
        }
        // Items the Mapping tracker has confirmed as covered although below their target.
        $confirmations = self::confirmations($courseid);
        foreach ($rows as $row) {
            $row->confirmed = $confirmations[$row->id] ?? null;
        }
        return (object) [
            'unit' => $unit,
            'rows' => $rows,
            'tasks' => array_values($tasks),
            'gaps' => $gaps,
        ];
    }

    /**
     * Confirmations from the Mapping tracker block (0.6.0 or later): items confirmed as covered in a course although
     * fewer activities are mapped than their target, with why, who and when.
     *
     * @param int $courseid
     * @return string[] competencyid => "Confirmed covered by ... on ...: note"
     */
    public static function confirmations(int $courseid): array {
        $class = '\\block_mappingtracker\\local\\coverage';
        if (!class_exists($class) || !method_exists($class, 'confirmations')) {
            return [];
        }
        // Once per course per request: a matrix is built for each unit.
        $cache = \cache::make_from_params(\cache_store::MODE_REQUEST, 'report_evidencereporter', 'mmconfirmations');
        $result = $cache->get($courseid);
        if ($result !== false) {
            return $result;
        }
        $result = [];
        try {
            foreach ($class::confirmations($courseid) as $competencyid => $c) {
                $result[(int) $competencyid] = get_string('mmconfirmed', 'report_evidencereporter', (object) [
                    'by' => $c->by, 'date' => dates::date((int) $c->time), 'note' => $c->note]);
            }
        } catch (\Throwable $e) {
            debugging('Evidence Reporter: Mapping tracker confirmations unavailable: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        $cache->set($courseid, $result);
        return $result;
    }

    /**
     * The competencies in tree order (each followed by its children), with their depth below the unit.
     *
     * @param stdClass[] $competencies
     * @param int $rootid
     * @return stdClass[]
     */
    private static function order(array $competencies, int $rootid): array {
        $children = [];
        foreach ($competencies as $c) {
            if ((int) $c->id !== $rootid) {
                $children[(int) $c->parentid][] = $c;
            }
        }
        foreach ($children as &$list) {
            usort($list, fn($a, $b) => [(int) $a->sortorder, (int) $a->id] <=> [(int) $b->sortorder, (int) $b->id]);
        }
        unset($list);
        $result = [];
        $walk = function (stdClass $c, int $depth) use (&$walk, &$result, $children) {
            $c->depth = $depth;
            $result[] = $c;
            foreach ($children[(int) $c->id] ?? [] as $child) {
                $walk($child, $depth + 1);
            }
        };
        $walk($competencies[$rootid], 0);
        return $result;
    }

    /**
     * Quiz questions mapped to the competencies, as slot numbers per quiz (random questions aren't included).
     *
     * @param int $courseid
     * @param int[] $competencyids
     * @return array cmid => competencyid => string[] ("Q3")
     */
    private static function quiz_questions(int $courseid, array $competencyids): array {
        global $DB;
        if (!question_mappings::is_available() || !$DB->get_manager()->table_exists('question_references')) {
            return [];
        }
        $slots = $DB->get_records_sql(
            "SELECT qs.id, cm.id AS cmid, qs.slot, qr.questionbankentryid
               FROM {quiz_slots} qs
               JOIN {quiz} q ON q.id = qs.quizid
               JOIN {modules} m ON m.name = 'quiz'
               JOIN {course_modules} cm ON cm.instance = q.id AND cm.module = m.id AND cm.deletioninprogress = 0
               JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :ctxlevel
               JOIN {question_references} qr ON qr.usingcontextid = ctx.id AND qr.component = 'mod_quiz'
                    AND qr.questionarea = 'slot' AND qr.itemid = qs.id
              WHERE q.course = :courseid
           ORDER BY cm.id, qs.slot",
            ['courseid' => $courseid, 'ctxlevel' => CONTEXT_MODULE]
        );
        if (!$slots) {
            return [];
        }
        $mapped = question_mappings::get_for_entries(array_map(fn($s) => (int) $s->questionbankentryid, $slots));
        $wanted = array_flip($competencyids);
        $result = [];
        foreach ($slots as $slot) {
            foreach (array_keys($mapped[(int) $slot->questionbankentryid] ?? []) as $competencyid) {
                if (isset($wanted[$competencyid])) {
                    $result[(int) $slot->cmid][$competencyid][] = get_string(
                        'mmquestion',
                        'report_evidencereporter',
                        (int) $slot->slot
                    );
                }
            }
        }
        return $result;
    }

    /**
     * The matrix as rows of plain text, for download.
     *
     * @param stdClass $matrix
     * @return array [columns, rows]
     */
    public static function table(stdClass $matrix): array {
        $str = fn($k, $a = null) => terms::str($k, $a);
        $columns = [$str('mmcode'), $str('mmcriterion')];
        foreach ($matrix->tasks as $task) {
            $columns[] = $task->name . ($task->version !== '' ? ' (' . $task->version . ')' : '');
        }
        $columns[] = $str('mmcovered');
        $rows = [];
        foreach ($matrix->rows as $row) {
            $line = [$row->idnumber, str_repeat('  ', $row->depth) . $row->name];
            foreach ($matrix->tasks as $task) {
                $line[] = self::cell_text($row, $task->cmid);
            }
            $line[] = ($row->covered ? get_string('yes') : $str('mmgap'))
                . (!empty($row->confirmed) ? ' (' . $row->confirmed . ')' : '');
            $rows[] = $line;
        }
        return [$columns, $rows];
    }

    /**
     * A cell as text: a tick, the questions, or "via unit".
     *
     * @param stdClass $row
     * @param int $cmid
     * @return string
     */
    public static function cell_text(stdClass $row, int $cmid): string {
        $state = $row->cells[$cmid] ?? null;
        if ($state === self::DIRECT) {
            return !empty($row->questions[$cmid]) ? implode(', ', $row->questions[$cmid]) : '✓';
        }
        if ($state === self::INHERITED) {
            return get_string('mminherited', 'report_evidencereporter');
        }
        return '';
    }

    /**
     * The matrix as HTML, for the page and the PDF.
     *
     * @param stdClass $matrix
     * @param bool $forpdf
     * @return string
     */
    public static function html(stdClass $matrix, bool $forpdf = false): string {
        $str = fn($k, $a = null) => terms::str($k, $a);
        $gap = $forpdf ? pdf_style::space(14) : '';
        $out = '';
        if (!$matrix->tasks) {
            return \html_writer::div($str('mmnotasks'), 'alert alert-warning');
        }
        $out .= \html_writer::tag('p', s($str('mmsummary', (object) [
            'rows' => count($matrix->rows),
            'tasks' => count($matrix->tasks),
            'gaps' => $matrix->gaps,
        ])));
        if ($matrix->gaps) {
            $out .= \html_writer::div($str('mmgaps', $matrix->gaps), 'alert alert-warning');
        }

        $table = new \html_table();
        $table->attributes['class'] = 'table table-sm table-bordered er-matrix';
        $head = [new \html_table_cell($str('mmcriterion'))];
        foreach ($matrix->tasks as $task) {
            $label = s($task->name) . ($task->version !== '' ? '<br><span class="small text-muted">' . s($task->version)
                . '</span>' : '');
            if (!$forpdf && $task->url) {
                $label = \html_writer::link($task->url, s($task->name)) . ($task->version !== ''
                    ? '<br><span class="small text-muted">' . s($task->version) . '</span>' : '');
            }
            $cell = new \html_table_cell($label);
            $cell->attributes['class'] = 'text-center';
            $head[] = $cell;
        }
        $head[] = new \html_table_cell($str('mmcovered'));
        $table->head = $head;
        if ($forpdf) {
            $first = 34;
            $each = max(6, (int) floor((100 - $first - 8) / count($matrix->tasks)));
            $table->size = array_merge([$first . '%'], array_fill(0, count($matrix->tasks), $each . '%'), ['8%']);
        }
        foreach ($matrix->rows as $row) {
            $indent = $forpdf ? str_repeat('&nbsp;&nbsp;&nbsp;', $row->depth) : '';
            $label = $indent . \html_writer::tag('strong', s($row->idnumber)) . ' ' . s($row->name);
            if (!empty($row->confirmed)) {
                $label .= ($forpdf ? '<br>' . $indent : '') . \html_writer::div(s($row->confirmed), 'small text-success');
            }
            $cells = [new \html_table_cell($label)];
            if (!$forpdf && $row->depth) {
                $cells[0]->style = 'padding-left: ' . (0.5 + $row->depth * 1.25) . 'rem';
            }
            foreach ($matrix->tasks as $task) {
                $text = self::cell_text($row, $task->cmid);
                $cell = new \html_table_cell($text === '' ? '' : s($text));
                $cell->attributes['class'] = 'text-center' . (($row->cells[$task->cmid] ?? null) === self::INHERITED
                    ? ' text-muted small' : '');
                $cells[] = $cell;
            }
            $cells[] = new \html_table_cell($row->covered ? get_string('yes')
                : \html_writer::span(s($str('mmgap')), 'badge bg-warning text-dark'));
            $tr = new \html_table_row($cells);
            if (!$row->covered) {
                $tr->attributes['class'] = 'table-warning';
            }
            $table->data[] = $tr;
        }
        $out .= $forpdf ? \html_writer::table($table) : \report_evidencereporter\output\sticky_table::render($table);
        $out .= \html_writer::tag('p', s($str('mmkey')), ['class' => 'small text-muted']);

        // The tasks themselves.
        $out .= $gap . \html_writer::tag('h3', $str('mmtasks'));
        $tasks = new \html_table();
        $tasks->attributes['class'] = 'table table-sm table-bordered';
        $tasks->head = [$str('mmtask'), $str('mmtype'), get_string('toolversion', 'report_evidencereporter'),
            terms::str('toolinstructions'), get_string('toolconditions', 'report_evidencereporter')];
        if ($forpdf) {
            $tasks->size = ['22%', '12%', '10%', '30%', '26%'];
        }
        foreach ($matrix->tasks as $task) {
            $tasks->data[] = [s($task->name) . ($task->hidden ? ' (' . get_string('hidden', 'grades') . ')' : '')
                . ($task->parts ? '<br><span class="small">' . implode('<br>', array_map('s', $task->parts)) . '</span>' : ''),
                s($task->modname), s($task->version), nl2br(s($task->instructions)), nl2br(s($task->conditions))];
        }
        $out .= \html_writer::table($tasks);
        return $out;
    }

    /**
     * The matrix as a PDF (landscape).
     *
     * @param stdClass $matrix
     * @param string $coursename
     * @return string
     */
    public static function pdf(stdClass $matrix, string $coursename): string {
        $str = fn($k, $a = null) => terms::str($k, $a);
        $title = $str('mmtitle') . ': ' . scope::unit_label($matrix->unit);
        $html = '<h1>' . s($title) . '</h1><p>' . s($coursename) . ' &middot; '
            . s($str('mmgenerated', dates::datetime(time()))) . '</p>' . self::html($matrix, true);
        $html = str_replace(['<table ', '<tr '], ['<table cellpadding="3" ', '<tr nobr="true" '], $html);
        return pdf_document::render($title, pdf_style::apply($html), 'L');
    }
}
