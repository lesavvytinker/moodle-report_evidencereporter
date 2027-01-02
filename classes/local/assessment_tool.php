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
 * A blank assessment tool for any activity other than a quiz: what the learner is asked to do, how it's judged, and
 * space to record the result.
 *
 * The judging part depends on how the activity is marked: a PC matrix (assignments with PC matrix feedback), the
 * rubric or marking guide, the checklist items, or the workshop assessment form. The criteria the activity is linked
 * to always follow, with result boxes, so the tool shows what was assessed against what.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class assessment_tool {
    use guide_parts;

    /** @var string[] Notes for the reviewer: things missing from the tool. */
    private array $reviewnotes = [];

    /** @var bool Whether the PC matrix took the place of the criteria table. */
    private bool $pcmatrix = false;

    /** @var stdClass[] An assignment's tasks. */
    private array $tasks = [];

    /**
     * Constructor.
     *
     * @param cm_info $cm Any activity Evidence Reporter reads evidence from
     */
    public function __construct(
        /** @var cm_info The activity. */
        private cm_info $cm
    ) {
    }

    /**
     * Notes for the reviewer from the last build.
     *
     * @return string[]
     */
    public function get_review_notes(): array {
        return $this->reviewnotes;
    }

    /**
     * The tool as HTML for the PDF renderer.
     *
     * @return string
     */
    public function build_html(): string {
        global $DB;
        $this->reviewnotes = [];
        $this->pcmatrix = false;
        $cm = $this->cm;
        $instance = $DB->get_record($cm->modname, ['id' => $cm->instance], '*', MUST_EXIST);
        $course = get_course($cm->course);
        $details = tool_details::get($cm->id);
        $sat = terms::get('satisfactory');
        $nys = terms::get('notsatisfactory');
        $competencies = $this->linked_competencies();

        $html = '<h1>' . s(terms::str('assessorguide')) . ': '
            . s($cm->get_formatted_name()) . '</h1>'
            . '<p><small>' . s(terms::str('assessmenttool_blank', dates::date(time())))
            . '</small></p>';

        // Tool details.
        $html .= '<h2>' . s(get_string('tooldetails', 'report_evidencereporter')) . '</h2>'
            . '<table border="1" cellpadding="4" width="100%">'
            . $this->row(get_string('course'), s(format_string(
                $course->fullname,
                true,
                ['context' => \context_course::instance($course->id)]
            )))
            . $this->row(get_string('activity'), s($cm->get_formatted_name()))
            . $this->row(get_string('assessmenttype', 'report_evidencereporter'), s(get_string('modulename', $cm->modname)))
            . $this->row(get_string('toolversion', 'report_evidencereporter'), $this->value($details->toolversion))
            . $this->row(get_string('toolreviewdate', 'report_evidencereporter'), $details->reviewdate
                ? s(dates::date($details->reviewdate)) : $this->notset())
            . $this->row(get_string('toolreviewedby', 'report_evidencereporter'), $this->value($details->reviewedby))
            . '</table>';
        if ($details->toolversion === '') {
            $this->reviewnotes[] = get_string('reviewnote_noversion', 'report_evidencereporter');
        }
        if (!$details->reviewdate) {
            $this->reviewnotes[] = get_string('reviewnote_noreview', 'report_evidencereporter');
        }

        // Units.
        $units = $this->units(array_keys($competencies));
        $html .= '<h2>' . s(terms::get('units')) . '</h2>';
        if ($units) {
            $html .= '<ul>' . implode('', array_map(fn($unit) => '<li>' . s($unit) . '</li>', $units)) . '</ul>';
        } else {
            $html .= '<p>' . $this->notset() . '</p>';
            $this->reviewnotes[] = get_string('reviewnote_nocompetencies', 'report_evidencereporter');
        }

        // Blank learner and assessment details.
        $html .= '<h2>' . s(terms::str('assessmentdetails')) . '</h2>'
            . '<table border="1" cellpadding="6" width="100%">';
        foreach (['blank_learnername', 'blank_learnerid', 'blank_assessorname', 'blank_dates', 'blank_location'] as $key) {
            $html .= $this->row(terms::str($key), '');
        }
        $html .= '</table>';

        // Instructions, conditions and the activity's settings.
        $individual = group_submissions::individual_evidence($cm);
        if ($individual && !$individual->ok) {
            $this->reviewnotes[] = terms::str('reviewnote_noindividual');
        }
        $intro = trim(strip_tags((string) ($instance->intro ?? ''))) !== ''
            ? $this->clean(format_module_intro($cm->modname, $instance, $cm->id, false)) : $this->notset();
        $html .= '<h2>' . s(get_string('assessorinstructions', 'report_evidencereporter')) . '</h2>'
            . '<table border="1" cellpadding="4" width="100%">'
            . $this->row(terms::str('toolinstructions'), $this->text($details->instructions))
            . $this->row(terms::str('learnerinstructions'), $intro)
            . $this->row(get_string('toolconditions', 'report_evidencereporter'), $this->text($details->conditions))
            . $this->row(get_string('toolresources', 'report_evidencereporter'), $this->text($details->resources))
            . ($individual ? $this->row(
                terms::str('toolindividual'),
                $individual->note !== '' ? $this->text($individual->note) : $this->notset()
            ) : '')
            . $this->settings_rows($instance)
            . $this->row(get_string('gradepass', 'grades'), $this->pass_mark())
            . '</table>';
        if ($details->instructions === '') {
            $this->reviewnotes[] = terms::str('reviewnote_noinstructions');
        }
        if ($details->conditions === '') {
            $this->reviewnotes[] = get_string('reviewnote_noconditions', 'report_evidencereporter');
        }

        // Reasonable adjustment.
        $html .= '<h2>' . s(get_string('tooladjustments', 'report_evidencereporter')) . '</h2>'
            . '<p>' . $this->text($details->adjustments) . '</p>'
            . '<table border="1" cellpadding="6" width="100%" nobr="true"><tr><td><strong>'
            . s(terms::str('adjustmentsmade')) . '</strong><br><br><br><br></td></tr></table>';
        if ($details->adjustments === '') {
            $this->reviewnotes[] = get_string('reviewnote_noadjustments', 'report_evidencereporter');
        }
        foreach (tool_details::TEXTFIELDS as $field) {
            if (tool_details::is_example($details->$field)) {
                $this->reviewnotes[] = get_string(
                    'reviewnote_example',
                    'report_evidencereporter',
                    terms::str('tool' . $field)
                );
            }
        }

        // How it's judged.
        $html .= $this->tasks_html()
            . $this->pcmatrix_html($instance, $competencies)
            . $this->grading_html()
            . $this->checklist_html($instance, $sat, $nys)
            . $this->workshop_html($instance);
        if (!$this->pcmatrix) {
            $html .= $this->criteria_html($competencies, $sat, $nys);
        }

        // Evidence seen, outcome across attempts, feedback and sign-off.
        $attempts = $this->attempts_allowed($instance);
        $html .= '<div nobr="true"><h2>' . s(get_string('evidencecollected', 'report_evidencereporter')) . '</h2>'
            . '<p><small>' . s(terms::str('evidencecollected_help')) . '</small></p>'
            . '<table border="1" cellpadding="6" width="100%"><tr><td><br><br><br><br></td></tr></table></div>'
            . '<div nobr="true"><h2>' . s(get_string('outcomesummary', 'report_evidencereporter')) . '</h2>'
            . '<table border="1" cellpadding="6" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
            . '<td width="20%">' . s(get_string('attemptnumber', 'report_evidencereporter')) . '</td>'
            . '<td width="20%">' . s(get_string('date')) . '</td>'
            . '<td width="35%">' . s(get_string('attemptresult', 'report_evidencereporter')) . '</td>'
            . '<td width="25%">' . s(terms::str('assessorinitials')) . '</td></tr>';
        for ($i = 1; $i <= $attempts; $i++) {
            $html .= '<tr><td width="20%">' . $i . '</td><td width="20%"></td><td width="35%">'
                . $this->boxes($sat, $nys) . '</td><td width="25%"></td></tr>';
        }
        $html .= '</table></div>'
            . '<div nobr="true"><h2>' . s(terms::str('generalfeedback')) . '</h2>'
            . '<table border="1" cellpadding="6" width="100%"><tr><td><br><br><br><br><br><br></td></tr></table></div>'
            . '<div nobr="true"><h2>' . s(get_string('signoff', 'report_evidencereporter')) . '</h2>'
            . '<table border="1" cellpadding="6" width="100%">'
            . '<tr><td colspan="3" width="100%"><strong>' . s(get_string('taskoutcome', 'report_evidencereporter'))
            . '</strong>: ' . $this->boxes($sat, $nys) . '</td></tr>'
            . $this->signature_row(terms::str('assessordeclaration'))
            . $this->signature_row(terms::str('learnerdeclaration'))
            . '</table></div>';

        if ($this->reviewnotes) {
            $html .= '<h2>' . s(get_string('reviewnotes', 'report_evidencereporter')) . '</h2>'
                . '<p><small>' . s(terms::str('reviewnotes_intro')) . '</small></p><ul>'
                . implode('', array_map(fn($note) => '<li>' . s($note) . '</li>', $this->reviewnotes)) . '</ul>';
        }
        return $html;
    }

    /**
     * Competencies linked to the activity, in their linked order.
     *
     * @return array competencyid => label ("PC1.1 Identify hazards")
     */
    private function linked_competencies(): array {
        global $DB;
        $records = $DB->get_records_sql(
            "SELECT c.id, c.idnumber, c.shortname, c.description, c.descriptionformat, c.parentid
               FROM {competency_modulecomp} mc
               JOIN {competency} c ON c.id = mc.competencyid
              WHERE mc.cmid = :cmid
           ORDER BY mc.sortorder, mc.id",
            ['cmid' => $this->cm->id]
        );
        $wordings = wording::listed(
            $records,
            \context_system::instance(),
            get_string('seesubpoints', 'report_evidencereporter')
        );
        $labels = [];
        foreach ($records as $record) {
            $name = $wordings[(int) $record->id];
            $labels[(int) $record->id] = trim((string) $record->idnumber) !== '' && $record->idnumber !== $name
                ? $record->idnumber . ' ' . $name : $name;
        }
        return $labels;
    }

    /**
     * Rows for the activity's own settings: dates, submission types, attempts.
     *
     * @param stdClass $instance
     * @return string HTML
     */
    private function settings_rows(stdClass $instance): string {
        global $DB;
        $rows = '';
        if ($this->cm->modname === 'assign') {
            $types = [];
            $configs = $DB->get_records_select(
                'assign_plugin_config',
                "assignment = :assignment AND subtype = 'assignsubmission' AND name = 'enabled' AND "
                    . $DB->sql_compare_text('value') . " = '1'",
                ['assignment' => $instance->id],
                'plugin'
            );
            foreach ($configs as $config) {
                if (get_string_manager()->string_exists('pluginname', 'assignsubmission_' . $config->plugin)) {
                    $types[] = get_string('pluginname', 'assignsubmission_' . $config->plugin);
                }
            }
            $rows .= $this->row(
                get_string('submissiontypes', 'report_evidencereporter'),
                $types ? s(implode(', ', $types)) : s(get_string('none'))
            );
            if (!empty($instance->teamsubmission)) {
                $rows .= $this->row(get_string('teamsubmission', 'mod_assign'), s(get_string('yes')));
            }
            $markers = multiple_markers::count($instance);
            if ($markers > 1) {
                $rows .= $this->row(get_string('markers', 'report_evidencereporter'), s(get_string(
                    'markerscount',
                    'report_evidencereporter',
                    ['count' => $markers, 'method' => multiple_markers::method_text($instance)]
                )));
            }
        }
        try {
            $dates = \core\activity_dates::get_dates_for_module($this->cm, 0);
        } catch (\Throwable $e) {
            $dates = [];
        }
        foreach ($dates as $date) {
            if (!empty($date['timestamp'])) {
                $label = rtrim(trim(strip_tags((string) ($date['label'] ?? $date['dataid'] ?? ''))), ':');
                $rows .= $this->row($label, s(dates::datetime((int) $date['timestamp'], 'strftimedaydatetime')));
            }
        }
        $attempts = $this->attempts_allowed($instance, false);
        if ($attempts !== null) {
            $rows .= $this->row(
                get_string('attemptsallowed', 'report_evidencereporter'),
                $attempts ? (string) $attempts : s(get_string('unlimited'))
            );
        }
        return $rows;
    }

    /**
     * Attempts allowed: from the assignment's settings, otherwise three rows on the form.
     *
     * @param stdClass $instance
     * @param bool $forform True: a number of rows for the outcome table (1 to 3); false: the setting, or null when none
     * @return int|null 0 = unlimited
     */
    private function attempts_allowed(stdClass $instance, bool $forform = true): ?int {
        $setting = null;
        if ($this->cm->modname === 'assign') {
            $method = (string) ($instance->attemptreopenmethod ?? 'none');
            $max = (int) ($instance->maxattempts ?? 1);
            $setting = $method === 'none' ? 1 : ($max < 0 ? 0 : $max);
        }
        if (!$forform) {
            return $setting;
        }
        return $setting ? max(1, min(3, $setting)) : 3;
    }

    /**
     * The grade to pass, or the scale used, e.g. "7.00 / 10.00" or "Satisfactory, Not yet satisfactory".
     *
     * @return string HTML
     */
    private function pass_mark(): string {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $items = \grade_item::fetch_all(['itemtype' => 'mod', 'itemmodule' => $this->cm->modname,
            'iteminstance' => $this->cm->instance, 'courseid' => $this->cm->course]) ?: [];
        // Prefer the whole-forum grade over ratings, and any item with a pass mark.
        usort($items, fn($a, $b) => [(float) $b->gradepass > 0, $this->cm->modname === 'forum' && $b->itemnumber == 1]
            <=> [(float) $a->gradepass > 0, $this->cm->modname === 'forum' && $a->itemnumber == 1]);
        $item = reset($items);
        if (!$item) {
            $this->reviewnotes[] = get_string('reviewnote_nograde', 'report_evidencereporter');
            return $this->notset();
        }
        if ((int) $item->gradetype === GRADE_TYPE_SCALE && $item->scaleid) {
            $scale = \grade_scale::fetch(['id' => $item->scaleid]);
            if ($scale) {
                $scale->load_items();
                $pass = (float) $item->gradepass > 0 ? ($scale->scale_items[(int) $item->gradepass - 1] ?? '') : '';
                return s(implode(', ', $scale->scale_items))
                    . ($pass !== '' ? '<br>' . s(terms::str('passfrom', $pass)) : '');
            }
        }
        if ((float) $item->gradepass <= 0) {
            $this->reviewnotes[] = terms::str('reviewnote_nopassmark');
            return $this->notset();
        }
        return s(format_float((float) $item->gradepass, 2) . ' / ' . format_float((float) $item->grademax, 2));
    }

    /**
     * Is PC matrix feedback turned on for this assignment?
     *
     * @param stdClass $instance
     * @return bool
     */
    private function uses_pcmatrix(stdClass $instance): bool {
        return $this->cm->modname === 'assign' && assignment_tasks::uses_pcmatrix((int) $instance->id);
    }

    /**
     * An assignment's tasks, each with the criteria it shows, and review notes for what doesn't add up.
     *
     * @return string HTML
     */
    private function tasks_html(): string {
        $this->tasks = $this->cm->modname === 'assign' ? assignment_tasks::get((int) $this->cm->id) : [];
        if (!$this->tasks) {
            return '';
        }
        $this->reviewnotes = array_merge($this->reviewnotes, array_values(assignment_tasks::problems((int) $this->cm->id)));
        $labels = checklist_mappings::labels(array_merge([], ...array_column($this->tasks, 'competencyids')));
        $out = '<h2>' . s(get_string('tasks', 'report_evidencereporter')) . '</h2>'
            . '<table border="1" cellpadding="4" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
            . '<td width="40%">' . s(get_string('mmtask', 'report_evidencereporter')) . '</td>'
            . '<td width="60%">' . s(terms::str('taskcompetencies')) . '</td></tr>';
        foreach ($this->tasks as $task) {
            $names = array_intersect_key($labels, array_flip($task->competencyids));
            $out .= '<tr nobr="true"><td width="40%">' . s($task->label) . '</td><td width="60%">'
                . ($names ? implode('<br>', array_map('s', $names)) : $this->notset()) . '</td></tr>';
        }
        return $out . '</table>';
    }

    /**
     * The tasks a criterion is shown in, for under its name.
     *
     * @param int $competencyid
     * @return string HTML, empty when the assignment has no tasks or none shows it
     */
    private function task_numbers(int $competencyid): string {
        $tasks = array_filter($this->tasks, fn($task) => in_array($competencyid, $task->competencyids, true));
        return $tasks ? '<br><small style="color:#5f6b76;">' . s(implode(', ', array_map(
            fn($task) => $task->heading,
            $tasks
        ))) . '</small>' : '';
    }

    /**
     * The PC matrix: one row per linked criterion, Met / Not yet boxes, and room for the evidence and comment.
     *
     * @param stdClass $instance
     * @param array $competencies competencyid => label
     * @return string HTML
     */
    private function pcmatrix_html(stdClass $instance, array $competencies): string {
        if (!$this->uses_pcmatrix($instance)) {
            return '';
        }
        $this->pcmatrix = true;
        $out = '<h2>' . s(get_string('pcmatrixheading', 'report_evidencereporter')) . '</h2>'
            . '<p><small>' . s(get_string('pcmatrixblank_help', 'report_evidencereporter')) . '</small></p>';
        if (!$competencies) {
            $this->reviewnotes[] = get_string('reviewnote_pcmatrixempty', 'report_evidencereporter');
            return $out . '<p>' . $this->notset() . '</p>';
        }
        $met = get_string('pcmet', 'report_evidencereporter');
        $notyet = get_string('pcnotyet', 'report_evidencereporter');
        $out .= '<table border="1" cellpadding="4" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
            . '<td width="40%">' . s(terms::get('competency')) . '</td>'
            . '<td width="22%">' . s(get_string('result', 'report_evidencereporter')) . '</td>'
            . '<td width="38%">' . s(get_string('evidenceandcomment', 'report_evidencereporter')) . '</td></tr>';
        foreach ($competencies as $id => $label) {
            $out .= '<tr nobr="true"><td width="40%">' . s($label) . $this->task_numbers($id) . '</td><td width="22%">'
                . $this->boxes($met, $notyet, '<br>') . '</td><td width="38%"></td></tr>';
        }
        return $out . '</table>';
    }

    /**
     * The rubric or marking guide, blank: every level with its score for a rubric; criteria, marker notes and
     * maximum scores for a marking guide.
     *
     * @return string HTML
     */
    private function grading_html(): string {
        global $CFG;
        $areas = ['assign' => ['mod_assign', 'submissions'], 'forum' => ['mod_forum', 'forum']];
        if (!isset($areas[$this->cm->modname])) {
            return '';
        }
        require_once($CFG->dirroot . '/grade/grading/lib.php');
        [$component, $area] = $areas[$this->cm->modname];
        try {
            $manager = get_grading_manager(\context_module::instance($this->cm->id), $component, $area);
            $method = $manager->get_active_method();
            if (!in_array($method, ['rubric', 'guide'], true)) {
                return '';
            }
            $controller = $manager->get_controller($method);
            if (!$controller->is_form_defined()) {
                return '';
            }
            $definition = $controller->get_definition();
        } catch (\Throwable $e) {
            return '';
        }
        $text = fn(?string $value) => s(trim(html_to_text((string) $value, 0, false)));
        $out = '<h2>' . s(terms::str($method === 'rubric' ? 'blankrubric' : 'blankguide'))
            . ': ' . s(format_string($definition->name)) . '</h2>';

        if ($method === 'rubric') {
            $out .= '<p><small>' . s(get_string('blankrubric_help', 'report_evidencereporter')) . '</small></p>'
                . '<table border="1" cellpadding="4" width="100%">';
            foreach ($definition->rubric_criteria ?? [] as $criterion) {
                $levels = $criterion['levels'] ?? [];
                $width = $levels ? floor(70 / count($levels)) : 70;
                $out .= '<tr nobr="true"><td width="30%" style="background-color:#f2f4f7;"><strong>'
                    . $text($criterion['description']) . '</strong></td>';
                foreach ($levels as $level) {
                    $out .= '<td width="' . $width . '%"><span style="font-size:11pt;">&#9633;</span> '
                        . $text($level['definition']) . ' <small>(' . format_float((float) $level['score'], -1) . ')</small></td>';
                }
                $out .= '</tr><tr><td colspan="' . (count($levels) + 1) . '" width="100%"><small>'
                    . s(get_string('remark', 'report_evidencereporter')) . ':</small><br><br></td></tr>';
            }
            return $out . '</table>';
        }

        $out .= '<table border="1" cellpadding="4" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
            . '<td width="45%">' . s(get_string('criterion', 'report_evidencereporter')) . '</td>'
            . '<td width="15%">' . s(get_string('score', 'report_evidencereporter')) . '</td>'
            . '<td width="40%">' . s(get_string('remark', 'report_evidencereporter')) . '</td></tr>';
        foreach ($definition->guide_criteria ?? [] as $criterion) {
            $markers = trim(html_to_text((string) ($criterion['descriptionmarkers'] ?? ''), 0, false));
            $out .= '<tr nobr="true"><td width="45%"><strong>' . $text($criterion['shortname']) . '</strong>'
                . ($markers !== '' ? '<br><small>' . nl2br(s($markers)) . '</small>' : '')
                . '</td><td width="15%">&nbsp;&nbsp;&nbsp;&nbsp;/ ' . format_float((float) $criterion['maxscore'], -1)
                . '</td><td width="40%"></td></tr>';
        }
        return $out . '</table>';
    }

    /**
     * The checklist's items, each with result boxes and room for a comment. Headings stay as headings.
     *
     * @param stdClass $instance
     * @param string $sat
     * @param string $nys
     * @return string HTML
     */
    private function checklist_html(stdClass $instance, string $sat, string $nys): string {
        global $DB;
        if ($this->cm->modname !== 'checklist') {
            return '';
        }
        $items = $DB->get_records_select(
            'checklist_item',
            'checklist = ? AND userid = 0 AND hidden = 0',
            [$instance->id],
            'position, id',
            'id, displaytext, itemoptional'
        );
        $out = '<h2>' . s(get_string('checklistitems', 'report_evidencereporter')) . '</h2>';
        // Competencies each item is mapped to (Map items to competencies), shown under the item.
        $mapped = checklist_mappings::get_for_cm((int) $this->cm->id);
        $labels = checklist_mappings::labels(array_merge([], ...array_values($mapped)));
        if (!$items) {
            $this->reviewnotes[] = get_string('reviewnote_nochecklistitems', 'report_evidencereporter');
            return $out . '<p>' . $this->notset() . '</p>';
        }
        $out .= '<table border="1" cellpadding="4" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
            . '<td width="50%">' . s(get_string('checklistitem', 'report_evidencereporter')) . '</td>'
            . '<td width="20%">' . s(get_string('result', 'report_evidencereporter')) . '</td>'
            . '<td width="30%">' . s(get_string('comment', 'report_evidencereporter')) . '</td></tr>';
        foreach ($items as $item) {
            $label = s(format_string($item->displaytext, true, ['escape' => false]));
            if ((int) $item->itemoptional === 2) {
                $out .= '<tr><td colspan="3" width="100%" style="background-color:#f2f4f7;"><strong>' . $label
                    . '</strong></td></tr>';
                continue;
            }
            if ((int) $item->itemoptional === 1) {
                $label .= ' <small>(' . s(get_string('optional', 'report_evidencereporter')) . ')</small>';
            }
            $itemlabels = array_map(fn($id) => $labels[$id] ?? '', $mapped[(int) $item->id] ?? []);
            if ($itemlabels = array_filter($itemlabels)) {
                $label .= '<br><small style="color:#5f6b76;">' . s(implode('; ', $itemlabels)) . '</small>';
            }
            $out .= '<tr nobr="true"><td width="50%">' . $label . '</td><td width="20%">'
                . $this->boxes($sat, $nys, '<br>') . '</td><td width="30%"></td></tr>';
        }
        return $out . '</table>';
    }

    /**
     * The workshop's assessment form, blank: its aspects and how each is scored.
     *
     * @param stdClass $instance
     * @return string HTML
     */
    private function workshop_html(stdClass $instance): string {
        global $DB;
        if ($this->cm->modname !== 'workshop') {
            return '';
        }
        $strategy = (string) $instance->strategy;
        $table = 'workshopform_' . $strategy;
        if (!$DB->get_manager()->table_exists($table)) {
            return '';
        }
        $aspects = $DB->get_records($table, ['workshopid' => $instance->id], 'sort, id');
        $out = '<h2>' . s(get_string('workshopform', 'report_evidencereporter')) . '</h2>';
        if (!$aspects) {
            return $out . '<p>' . $this->notset() . '</p>';
        }
        $text = fn(?string $value) => nl2br(s(trim(html_to_text((string) $value, 0, false))));
        $levels = [];
        if ($strategy === 'rubric' && $DB->get_manager()->table_exists('workshopform_rubric_levels')) {
            foreach ($DB->get_records_list('workshopform_rubric_levels', 'dimensionid', array_keys($aspects), 'grade') as $level) {
                $levels[$level->dimensionid][] = $level;
            }
        }
        $out .= '<table border="1" cellpadding="4" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
            . '<td width="50%">' . s(get_string('aspect', 'report_evidencereporter')) . '</td>'
            . '<td width="20%">' . s(get_string('score', 'report_evidencereporter')) . '</td>'
            . '<td width="30%">' . s(get_string('comment', 'report_evidencereporter')) . '</td></tr>';
        $box = '<span style="font-size:11pt;">&#9633;</span> ';
        foreach ($aspects as $aspect) {
            $score = '';
            if ($strategy === 'accumulative') {
                $score = '&nbsp;&nbsp;&nbsp;&nbsp;/ ' . s((string) abs((int) $aspect->grade));
            } else if ($strategy === 'numerrors') {
                $score = $box . s(trim(strip_tags((string) $aspect->grade0)) ?: get_string('no')) . '<br>'
                    . $box . s(trim(strip_tags((string) $aspect->grade1)) ?: get_string('yes'));
            } else if ($strategy === 'rubric') {
                $score = implode('<br>', array_map(fn($level) => $box . $text($level->definition)
                    . ' <small>(' . (int) $level->grade . ')</small>', $levels[$aspect->id] ?? []));
            }
            $out .= '<tr nobr="true"><td width="50%">' . $text($aspect->description) . '</td><td width="20%">' . $score
                . '</td><td width="30%"></td></tr>';
        }
        return $out . '</table>';
    }

    /**
     * The criteria the activity is linked to, each with result boxes and room for a comment.
     *
     * @param array $competencies competencyid => label
     * @param string $sat
     * @param string $nys
     * @return string HTML
     */
    private function criteria_html(array $competencies, string $sat, string $nys): string {
        $out = '<h2>' . s(get_string('criteriaassessed', 'report_evidencereporter')) . '</h2>';
        if (!$competencies) {
            return $out . '<p>' . $this->notset() . '</p>';
        }
        $out .= '<table border="1" cellpadding="4" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
            . '<td width="45%">' . s(terms::get('competency')) . '</td>'
            . '<td width="25%">' . s(get_string('result', 'report_evidencereporter')) . '</td>'
            . '<td width="30%">' . s(get_string('comment', 'report_evidencereporter')) . '</td></tr>';
        foreach ($competencies as $id => $label) {
            $out .= '<tr nobr="true"><td width="45%">' . s($label) . $this->task_numbers($id) . '</td><td width="25%">'
                . $this->boxes($sat, $nys, '<br>') . '</td><td width="30%"></td></tr>';
        }
        return $out . '</table>';
    }
}
