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
use stdClass;

/**
 * Pre-use review of an assessment tool (Outcome Standard 1.3): the checks a reviewer answers, against the principles
 * of assessment and rules of evidence, and the tool's own facts shown beside each check (what it's linked to, how the
 * unit is covered in the course, its tool details, pass mark, attempts and so on) so the review is about this tool,
 * not a generic checklist.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tool_review {
    /** @var string[] Answers to a check. */
    public const RESPONSES = ['yes', 'no', 'na'];

    /** @var array check => facts shown beside it, in order. */
    public const CHECKS = [
        'validity' => ['competencies', 'tasks', 'unitcoverage', 'uncovered'],
        'sufficiency' => ['onlysource', 'gradepass'],
        'authenticity' => ['statement', 'submissiontypes', 'individual'],
        'currency' => ['toolversion', 'reviewdate', 'lastchanged'],
        'reliability' => ['instructions', 'guidenotes', 'workflow'],
        'fairness' => ['adjustments', 'declarations'],
        'flexibility' => ['attempts', 'resources'],
        'conditions' => ['conditions', 'resources'],
    ];

    /**
     * Activities in a course that can be reviewed: types Evidence Reporter reads, not being deleted.
     *
     * @param int $courseid
     * @return cm_info[] cmid => cm
     */
    public static function get_tools(int $courseid): array {
        $modnames = tool_details::get_modnames();
        $tools = [];
        foreach (get_fast_modinfo($courseid)->get_cms() as $cm) {
            if (in_array($cm->modname, $modnames, true) && !$cm->deletioninprogress) {
                $tools[(int) $cm->id] = $cm;
            }
        }
        return $tools;
    }

    /**
     * The facts shown beside a check, as HTML.
     *
     * @param array $facts From {@see facts()}
     * @param string $check
     * @return string
     */
    public static function facts_html(array $facts, string $check): string {
        $rows = '';
        foreach (self::CHECKS[$check] as $key) {
            if (empty($facts[$key])) {
                continue;
            }
            $f = $facts[$key];
            $flag = $f['ok'] === null ? '' : ($f['ok']
                ? \html_writer::span(get_string('preusefactok', 'report_evidencereporter'), 'badge bg-success ms-1')
                : \html_writer::span(get_string('preusefactcheck', 'report_evidencereporter'), 'badge bg-warning text-dark ms-1'));
            $value = nl2br(s($f['value'])) . $flag;
            if (!empty($f['items'])) {
                $value .= \html_writer::alist(array_map('s', $f['items']), ['class' => 'small mb-0']);
            }
            $rows .= \html_writer::tag('dt', s($f['label']), ['class' => 'col-sm-4 fw-normal text-muted'])
                . \html_writer::tag('dd', $value, ['class' => 'col-sm-8']);
        }
        return $rows ? \html_writer::tag('dl', $rows, ['class' => 'row small er-toolfacts mb-2']) : '';
    }

    /**
     * The tool's facts, as shown beside the checks (and kept in the review when it's finalised).
     *
     * @param cm_info $cm
     * @return array fact => ['label' => string, 'value' => string, 'ok' => bool|null, 'items' => string[]]
     */
    public static function facts(cm_info $cm): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $str = fn($key, $a = null) => terms::str($key, $a);
        $fact = fn(string $key, string $value, ?bool $ok = null, array $items = []) => [
            'label' => $str('toolfact_' . $key), 'value' => $value, 'ok' => $ok, 'items' => array_values($items)];
        $facts = [];
        $details = tool_details::get((int) $cm->id);
        $notset = $str('toolfactnotset');
        $filled = fn(string $text) => trim($text) !== '' && !tool_details::is_example($text);
        // The full text, as plain text with its line breaks: reviewers judge the whole thing.
        $excerpt = fn(string $text) => trim(preg_replace(
            "/\n{3,}/",
            "\n\n",
            str_replace("\r\n", "\n", strip_tags($text) === $text ? $text : html_to_text($text, 0, false))
        ));

        // What the tool is linked to, and how its units are covered in the course.
        $coverage = self::coverage($cm);
        $facts['competencies'] = $fact(
            'competencies',
            $coverage->linked ? $str('toolfactcount', count($coverage->linked)) : $str('toolfactnone'),
            (bool) $coverage->linked,
            $coverage->linked
        );
        if ($tasks = $cm->modname === 'assign' ? assignment_tasks::get((int) $cm->id) : []) {
            $labels = checklist_mappings::labels(array_merge([], ...array_column($tasks, 'competencyids')));
            $facts['tasks'] = $fact(
                'tasks',
                $str('toolfactcount', count($tasks)),
                !assignment_tasks::problems((int) $cm->id),
                array_map(fn($task) => $task->label . ' (' . (implode(', ', array_intersect_key(
                    $labels,
                    array_flip($task->competencyids)
                )) ?: $str('toolfactnone')) . ')', $tasks)
            );
        }
        $unitlines = [];
        foreach ($coverage->units as $unit) {
            $unitlines[] = $str('toolfactunitline', $unit);
        }
        $facts['unitcoverage'] = $fact('unitcoverage', $coverage->units ? '' : $str('toolfactnone'), null, $unitlines);
        $facts['uncovered'] = $fact(
            'uncovered',
            $coverage->uncovered ? $str('toolfactcount', count($coverage->uncovered)) : $str('toolfactnone'),
            !$coverage->uncovered,
            $coverage->uncovered
        );
        $facts['onlysource'] = $fact(
            'onlysource',
            $coverage->onlysource ? $str('toolfactcount', count($coverage->onlysource)) : $str('toolfactnone'),
            null,
            $coverage->onlysource
        );

        // Pass mark.
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => $cm->modname, 'iteminstance' => $cm->instance,
            'itemnumber' => 0, 'courseid' => $cm->course]);
        $haspass = $item && (float) $item->gradepass > 0;
        $facts['gradepass'] = $fact(
            'gradepass',
            $haspass ? format_float((float) $item->gradepass, 2) . ' / ' . format_float((float) $item->grademax, 2) : $notset,
            $haspass
        );

        // Activity settings that bear on authenticity, flexibility and reliability.
        $instance = $DB->get_record($cm->modname, ['id' => $cm->instance]);
        $na = $str('toolfactna');
        $statement = $na;
        $statementok = null;
        $types = $na;
        $attempts = $na;
        $workflow = $na;
        if ($cm->modname === 'assign' && $instance) {
            $statementok = !empty($instance->requiresubmissionstatement);
            $statement = $statementok ? get_string('yes') : get_string('no');
            $plugins = $DB->get_fieldset_select(
                'assign_plugin_config',
                'plugin',
                "assignment = :id AND subtype = 'assignsubmission' AND name = 'enabled' AND value = '1'",
                ['id' => $instance->id]
            );
            $types = $plugins ? implode(', ', array_map(
                fn($p) => get_string('pluginname', 'assignsubmission_' . $p),
                $plugins
            )) : $str('toolfactnone');
            $attempts = (int) $instance->maxattempts === -1 ? $str('toolfactunlimited') : (string) (int) $instance->maxattempts;
            $workflow = empty($instance->markingworkflow) ? get_string('no') : get_string('yes');
            $markers = multiple_markers::count($instance);
            if ($markers > 1) {
                $workflow .= '. ' . $str('markerscount', ['count' => $markers,
                    'method' => multiple_markers::method_text($instance)]);
            }
        } else if ($cm->modname === 'quiz' && $instance) {
            $attempts = (int) $instance->attempts === 0 ? $str('toolfactunlimited') : (string) (int) $instance->attempts;
        }
        $facts['statement'] = $fact('statement', $statement, $statementok);
        $facts['submissiontypes'] = $fact('submissiontypes', $types);
        // Learners submitting in groups are still judged one by one.
        $individual = group_submissions::individual_evidence($cm);
        if ($individual) {
            $lines = [];
            foreach ($individual->units as $label => $names) {
                $lines[] = $label . ': ' . ($names ? implode(', ', $names) : $str('toolfactnone'));
            }
            $value = $individual->note !== '' ? $individual->note : $str($individual->ok ? 'individualother' : 'individualnone');
            $facts['individual'] = $fact('individual', $value, $individual->ok, $lines);
        }
        $facts['attempts'] = $fact('attempts', $attempts);
        $facts['workflow'] = $fact('workflow', $workflow);

        // Tool details.
        $facts['toolversion'] = $fact(
            'toolversion',
            $filled($details->toolversion) ? $details->toolversion : $notset,
            $filled($details->toolversion)
        );
        $facts['reviewdate'] = $fact(
            'reviewdate',
            $details->reviewdate ? dates::date($details->reviewdate) . ($filled($details->reviewedby)
                ? ', ' . $details->reviewedby : '') : $notset,
            $details->reviewdate > 0
        );
        $changed = (int) ($instance->timemodified ?? 0);
        $facts['lastchanged'] = $fact('lastchanged', $changed ? dates::date($changed) : $notset);
        foreach (['instructions', 'conditions', 'resources', 'adjustments'] as $field) {
            $facts[$field] = $fact(
                $field,
                $filled($details->$field) ? $excerpt($details->$field) : $notset,
                $filled($details->$field)
            );
        }
        $facts['declarations'] = $fact(
            'declarations',
            reasonable_adjustments::available($cm) ? get_string('yes') : get_string('no'),
            reasonable_adjustments::available($cm)
        );

        // The assessor guide's notes on what's missing.
        $notes = [];
        if (assessor_guide::supports($cm->modname)) {
            $guide = new assessor_guide($cm);
            $guide->build_html();
            $notes = $guide->get_review_notes();
        }
        $facts['guidenotes'] = $fact(
            'guidenotes',
            assessor_guide::supports($cm->modname) ? ($notes ? $str('toolfactcount', count($notes)) : $str('toolfactnone'))
                : $na,
            assessor_guide::supports($cm->modname) ? !$notes : null,
            $notes
        );
        return $facts;
    }

    /**
     * How the tool covers its units: what it's linked to, how many of each unit's criteria the course covers, the
     * criteria nothing in the course covers, and those only this tool covers.
     *
     * @param cm_info $cm
     * @return stdClass linked, units (unit, criteria, bytool, incourse), uncovered, onlysource: string[] / array[]
     */
    public static function coverage(cm_info $cm): stdClass {
        global $DB;
        $result = (object) ['linked' => [], 'units' => [], 'uncovered' => [], 'onlysource' => []];
        $links = $DB->get_records_sql(
            "SELECT mc.id, mc.cmid, c.id AS competencyid, c.path, c.shortname, c.idnumber
               FROM {competency_modulecomp} mc
               JOIN {course_modules} cm ON cm.id = mc.cmid
               JOIN {competency} c ON c.id = mc.competencyid
              WHERE cm.course = :courseid AND cm.deletioninprogress = 0",
            ['courseid' => $cm->course]
        );
        $mine = array_filter($links, fn($l) => (int) $l->cmid === (int) $cm->id);
        foreach ($mine as $link) {
            $result->linked[] = scope::unit_label($link);
        }
        sort($result->linked);
        $under = fn(stdClass $comp, int $ancestorid) => (int) $comp->competencyid === $ancestorid
            || strpos($comp->path, '/' . $ancestorid . '/') !== false;
        foreach (marking::get_units((int) $cm->course) as $unit) {
            if (!array_filter($mine, fn($l) => $under($l, (int) $unit->id))) {
                continue;
            }
            // The unit's criteria: competencies under it with nothing under them.
            $like = $DB->sql_like('c.path', ':path');
            $criteria = $DB->get_records_sql(
                "SELECT c.id, c.path, c.shortname, c.idnumber
                   FROM {competency} c
                  WHERE {$like}
                        AND NOT EXISTS (SELECT 1 FROM {competency} ch WHERE ch.parentid = c.id)",
                ['path' => '%/' . $unit->id . '/%']
            );
            $bytool = 0;
            $incourse = 0;
            foreach ($criteria as $criterion) {
                // Covered by a link to the criterion or to anything between it and the unit.
                $ancestors = array_values(array_filter(array_map('intval', explode('/', trim($criterion->path, '/')))));
                $ids = array_merge([(int) $criterion->id], array_slice(
                    $ancestors,
                    (int) array_search((int) $unit->id, $ancestors, true)
                ));
                $covering = array_filter($links, fn($l) => in_array((int) $l->competencyid, $ids, true));
                $cms = array_unique(array_map(fn($l) => (int) $l->cmid, $covering));
                $label = scope::unit_label($criterion);
                if (in_array((int) $cm->id, $cms, true)) {
                    $bytool++;
                    if (count($cms) === 1) {
                        $result->onlysource[] = $label;
                    }
                }
                if ($cms) {
                    $incourse++;
                } else {
                    $result->uncovered[] = $label;
                }
            }
            $result->units[] = ['unit' => $unit->label, 'criteria' => count($criteria), 'bytool' => $bytool,
                'incourse' => $incourse];
        }
        return $result;
    }
}
