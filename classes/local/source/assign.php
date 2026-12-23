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

namespace report_evidencereporter\local\source;

use report_evidencereporter\local\advanced_grading;
use moodle_url;
use report_evidencereporter\local\evidence_pack;
use report_evidencereporter\local\feedback_visibility;
use report_evidencereporter\local\group_submissions;
use report_evidencereporter\local\multiple_markers;
use report_evidencereporter\local\terms;
use stdClass;

/**
 * Assignments: links to the grader on the learner, every graded attempt with its feedback, and in the pack the
 * submitted files, online text, feedback files and annotated PDF.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class assign extends base {
    #[\Override]
    public function get_modname(): string {
        return 'assign';
    }

    #[\Override]
    public function get_description(): string {
        return terms::str('sourcedesc_assign');
    }

    #[\Override]
    public function get_url(stdClass $row): ?moodle_url {
        // The grader opens on this learner: submission, mark and feedback together.
        return new moodle_url('/mod/assign/view.php', ['id' => (int) $row->cmid, 'action' => 'grader',
            'userid' => (int) ($row->userid ?? 0)]);
    }

    #[\Override]
    public function can_view_unreleased(\context_module $context): bool {
        return has_capability('mod/assign:grade', $context);
    }

    #[\Override]
    public function get_similarity_html(stdClass $row): string {
        global $DB;
        $cm = get_coursemodule_from_id('assign', (int) $row->cmid);
        if (!$cm) {
            return '';
        }
        $group = group_submissions::get((int) $cm->id, (int) $row->userid);
        $submission = $group ? $group->submission : $DB->get_record('assign_submission', ['assignment' => $cm->instance,
            'userid' => (int) $row->userid, 'groupid' => 0, 'latest' => 1]);
        if (!$submission) {
            return '';
        }
        $context = \context_module::instance($cm->id);
        $base = ['userid' => (int) $row->userid, 'cmid' => (int) $cm->id, 'course' => (int) $cm->course];
        $parts = [];
        $files = get_file_storage()->get_area_files(
            $context->id,
            'assignsubmission_file',
            'submission_files',
            $submission->id,
            'filename',
            false
        );
        foreach ($files as $file) {
            $links = \report_evidencereporter\local\similarity::get_links($base + ['file' => $file]);
            if ($links !== '') {
                $parts[] = s($file->get_filename()) . ': ' . $links;
            }
        }
        $onlinetext = $DB->get_field('assignsubmission_onlinetext', 'onlinetext', ['submission' => $submission->id]);
        if ($onlinetext !== false && trim(strip_tags((string) $onlinetext)) !== '') {
            $links = \report_evidencereporter\local\similarity::get_links($base + ['content' => trim($onlinetext),
                'assignment' => (int) $cm->instance]);
            if ($links !== '') {
                $parts[] = s(get_string('packonlinetext', 'report_evidencereporter')) . ': ' . $links;
            }
        }
        return implode('<br>', $parts);
    }

    #[\Override]
    public function has_attempts(): bool {
        return true;
    }

    #[\Override]
    public function format_attempt(stdClass $row, stdClass $result, bool $canseeunreleased, bool $viewfullnames): stdClass {
        $value = null;
        $overallfeedback = '';
        $showmarks = true;
        $showfeedback = true;
        $value = $row->assigngrade === null ? null : (float) $row->assigngrade;
        $result->url = new moodle_url(
            '/mod/assign/view.php',
            ['id' => $row->cmid, 'action' => 'grader', 'userid' => $row->userid]
        );
        // Earlier attempts were released when the attempt was reopened; the latest follows workflow and hiding.
        if (!empty($row->islatest)) {
            $released = feedback_visibility::is_released($row);
        } else {
            $released = feedback_visibility::is_released((object) ['gradeitemhidden' => $row->gradeitemhidden]);
        }
        $result->released = $released;
        if (!$released && !$canseeunreleased) {
            $showmarks = $showfeedback = false;
        }
        if (!empty($row->graderid)) {
            $person = new stdClass();
            foreach (\core_user\fields::get_name_fields() as $namefield) {
                $person->{$namefield} = $row->{'g_' . $namefield} ?? '';
            }
            $result->marker = fullname($person, $viewfullnames);
        }
        if ($row->feedbacktext !== null && trim(strip_tags($row->feedbacktext)) !== '') {
            $context = \context_module::instance((int) $row->cmid, IGNORE_MISSING) ?: \context_system::instance();
            $overallfeedback = format_text($row->feedbacktext, (int) $row->feedbackformat, ['context' => $context]);
        }
        return (object) ['value' => $value, 'showmarks' => $showmarks, 'showfeedback' => $showfeedback,
            'overallfeedback' => $overallfeedback];
    }

    #[\Override]
    public function add_attempt_to_pack(
        evidence_pack $pack,
        string $folder,
        \cm_info $cm,
        stdClass $row,
        stdClass $attempt,
        array $compnames
    ): void {
        global $DB;
        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();
        $assign = null;
        $showfeedback = $pack->includes_feedback() && ($attempt->released || $attempt->canseeunreleased);

        $record = $pack->attempt_header_html($cm, $attempt, $compnames);
        if ($pack->includes_feedback()) {
            $record .= '<h3>' . s(get_string('feedback', 'report_evidencereporter')) . '</h3>'
                . ($attempt->feedback !== '' ? $attempt->feedback : '<p>-</p>');
        } else {
            $record .= '<p><em>' . s(terms::str('feedbackexcluded')) . '</em></p>';
        }

        // Every marker's own mark, for staff.
        $markers = $attempt->canseeunreleased ? multiple_markers::get((int) $row->attemptid, (int) $row->gradeitemid) : null;
        if ($markers) {
            $record .= '<h3>' . s(get_string('markers', 'report_evidencereporter')) . '</h3><ul><li>'
                . implode('</li><li>', array_map('s', multiple_markers::lines($markers, $pack->get_identity()))) . '</li></ul>'
                . '<p>' . s(get_string('markersfinal', 'report_evidencereporter', $markers->method)) . '</p>'
                . '<p><small>' . s(get_string('markersnote', 'report_evidencereporter')) . '</small></p>';
        }
        // In a group assignment the work is kept against the group.
        $group = group_submissions::get((int) $cm->id, $pack->get_userid(), (int) $attempt->attemptno);
        if ($group) {
            $record .= self::group_html($group, $pack);
        }
        $submission = $group ? $group->submission : $DB->get_record('assign_submission', ['assignment' => $cm->instance,
            'userid' => $pack->get_userid(), 'attemptnumber' => $attempt->attemptno - 1, 'groupid' => 0]);
        if ($submission) {
            $record .= '<h3>' . s(get_string('packsubmission', 'report_evidencereporter')) . '</h3><p>'
                . s(get_string('submissionstatus_' . $submission->status, 'mod_assign')) . '</p>';
            $onlinetext = $DB->get_record('assignsubmission_onlinetext', ['submission' => $submission->id]);
            if ($onlinetext && trim(strip_tags((string) $onlinetext->onlinetext)) !== '') {
                $text = format_text(
                    $onlinetext->onlinetext,
                    (int) $onlinetext->onlineformat,
                    ['context' => $context, 'noclean' => false]
                );
                $text = $pack->get_identity()->text($text);
                $pack->add_content(
                    $folder . '/' . get_string('packonlinetext', 'report_evidencereporter') . '.html',
                    $pack->html_document(get_string('packonlinetext', 'report_evidencereporter'), $text)
                );
            }
            // Files from every submission plugin (file uploads, Poodll recordings and other add-ons), and what plugins
            // that keep their content elsewhere show for it (e.g. a cloud recording's link or transcript).
            $assign = self::get_assign($context, $cm);
            $areas = self::plugin_file_areas(
                $assign ? $assign->get_submission_plugins() : [],
                'assignsubmission',
                [['assignsubmission_file', 'submission_files']]
            );
            $subfolder = $folder . '/' . get_string('packsubmittedfiles', 'report_evidencereporter');
            foreach ($areas as [$component, $area]) {
                $files = $fs->get_area_files($context->id, $component, $area, $submission->id, 'filepath, filename', false);
                foreach ($files as $file) {
                    $pack->add_file($subfolder, $file);
                }
            }
            $record .= self::other_submission_content($assign, $submission, $pack);
        }

        if ($showfeedback) {
            // The rubric or marking guide as filled in: the level or score and the remark for each criterion.
            $record .= self::grading_html($context, (int) $row->attemptid, $markers, $pack);

            // What other feedback plugins show: a PC matrix's result, files and comment for each criterion, for example.
            $assign ??= self::get_assign($context, $cm);
            $record .= self::other_feedback_content($assign, (int) $row->attemptid, $pack);

            // Files from every feedback plugin (annotated PDFs, feedback files, Poodll audio or video feedback...).
            $assign ??= self::get_assign($context, $cm);
            $areas = self::plugin_file_areas(
                $assign ? $assign->get_feedback_plugins() : [],
                'assignfeedback',
                [['assignfeedback_file', 'feedback_files'], ['assignfeedback_editpdf', 'download']]
            );
            $fbfolder = $folder . '/' . get_string('packfeedbackfiles', 'report_evidencereporter');
            foreach ($areas as [$component, $area]) {
                $files = $fs->get_area_files($context->id, $component, $area, (int) $row->attemptid, 'filepath, filename', false);
                foreach ($files as $file) {
                    $pack->add_file($fbfolder, $file);
                }
            }
        }

        $pack->add_content(
            $folder . '/' . get_string('packattemptrecord', 'report_evidencereporter') . '.pdf',
            $pack->html_to_pdf($cm->get_formatted_name(), $record)
        );
    }

    /**
     * Who submitted in a group assignment, for the attempt record.
     *
     * @param stdClass $group From {@see group_submissions::get()}
     * @param evidence_pack $pack
     * @return string
     */
    private static function group_html(stdClass $group, evidence_pack $pack): string {
        $str = fn($key) => terms::str($key);
        $identity = $pack->get_identity();
        $warning = group_submissions::warning($group);
        return '<h3>' . s($str('groupsubmission')) . '</h3><table border="1" cellpadding="4" width="100%">'
            . $pack->table_row(get_string('group'), s($identity->text($group->groupname)))
            . ($group->groupingname !== ''
                ? $pack->table_row(get_string('grouping', 'group'), s($identity->text($group->groupingname))) : '')
            . $pack->table_row($str('groupothers'), s(group_submissions::members_text($group, $identity) ?: '-'))
            . '</table><p><small>' . s($str('groupmembersnote')) . '</small></p>'
            . ($warning !== '' ? '<p><strong>' . s($warning) . '</strong></p>' : '');
    }

    /**
     * The assignment, for asking its submission and feedback plugins about their content.
     *
     * @param \context_module $context
     * @param \cm_info $cm
     * @return \assign|null
     */
    private static function get_assign(\context_module $context, \cm_info $cm): ?\assign {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        try {
            return new \assign($context, $cm, $cm->get_course());
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * File areas of the enabled plugins, plus the core ones, without repeats.
     *
     * @param \assign_plugin[] $plugins
     * @param string $prefix assignsubmission or assignfeedback
     * @param array $core [component, area] pairs always included
     * @return array [component, area] pairs
     */
    private static function plugin_file_areas(array $plugins, string $prefix, array $core): array {
        $areas = [];
        foreach ($core as [$component, $area]) {
            $areas[$component . '/' . $area] = [$component, $area];
        }
        foreach ($plugins as $plugin) {
            try {
                if (!$plugin->is_enabled()) {
                    continue;
                }
                foreach (array_keys($plugin->get_file_areas() ?: []) as $area) {
                    $component = $prefix . '_' . $plugin->get_type();
                    $areas[$component . '/' . $area] = [$component, $area];
                }
            } catch (\Throwable $e) {
                continue;
            }
        }
        return array_values($areas);
    }

    /**
     * What submission plugins other than files, online text and comments show for this submission, keeping their
     * layout (lists, tables: e.g. one row per criterion for RPL evidence), plus links to anything outside Moodle
     * (e.g. Cloud Poodll, whose recordings live in the cloud).
     *
     * @param \assign|null $assign
     * @param stdClass $submission
     * @param evidence_pack $pack
     * @return string HTML for the attempt record
     */
    private static function other_submission_content(?\assign $assign, stdClass $submission, evidence_pack $pack): string {
        if (!$assign) {
            return '';
        }
        $html = self::plugin_views($assign->get_submission_plugins(), ['file', 'onlinetext', 'comments'], $submission, $pack);
        return $html !== '' ? '<h3>' . s(get_string('packothersubmission', 'report_evidencereporter')) . '</h3>' . $html : '';
    }

    /**
     * The rubric or marking guide as filled in for this attempt. With more than one marker, each one's own.
     *
     * @param \context_module $context
     * @param int $gradeid The attempt's assign_grades ID
     * @param stdClass|null $markers From {@see multiple_markers::get()}
     * @param evidence_pack $pack
     * @return string HTML for the attempt record
     */
    private static function grading_html(
        \context_module $context,
        int $gradeid,
        ?stdClass $markers,
        evidence_pack $pack
    ): string {
        $table = fn(int $raterid): string => advanced_grading::table_html(
            $context,
            'mod_assign',
            'submissions',
            $gradeid,
            $pack->get_identity(),
            $raterid
        );
        $html = '';
        foreach ($markers->markers ?? [] as $marker) {
            $own = $table((int) $marker->userid);
            $html .= $own !== '' ? '<p><strong>' . s($pack->get_identity()->staff($marker->name)) . '</strong></p>' . $own : '';
        }
        $html = $html !== '' ? $html : $table(0);
        return $html !== '' ? '<h3>' . s(get_string('gradingresults', 'report_evidencereporter')) . '</h3>' . $html : '';
    }

    /**
     * What feedback plugins other than comments, files and annotated PDFs show for this attempt, such as the PC matrix:
     * the result, evidence files and comment for each criterion, including the ones not met.
     *
     * @param \assign|null $assign
     * @param int $gradeid The attempt's assign_grades ID
     * @param evidence_pack $pack
     * @return string HTML for the attempt record
     */
    private static function other_feedback_content(?\assign $assign, int $gradeid, evidence_pack $pack): string {
        global $DB;
        $grade = $assign && $gradeid ? $DB->get_record('assign_grades', ['id' => $gradeid]) : null;
        return $grade ? self::plugin_views($assign->get_feedback_plugins(), ['comments', 'file', 'editpdf'], $grade, $pack) : '';
    }

    /**
     * What plugins show for a submission or a grade.
     *
     * @param \assign_plugin[] $plugins
     * @param string[] $skip Types shown elsewhere in the pack
     * @param stdClass $item The submission or grade
     * @param evidence_pack $pack
     * @return string HTML
     */
    private static function plugin_views(array $plugins, array $skip, stdClass $item, evidence_pack $pack): string {
        global $CFG;
        $html = '';
        foreach ($plugins as $plugin) {
            try {
                if (
                    in_array($plugin->get_type(), $skip, true) || !$plugin->is_enabled()
                        || !$plugin->is_visible() || $plugin->is_empty($item)
                ) {
                    continue;
                }
                $view = (string) $plugin->view($item);
            } catch (\Throwable $e) {
                continue;
            }
            // Links to files in this Moodle are left out: the files themselves are in the pack. Links
            // elsewhere (e.g. Cloud Poodll recordings) are listed, as the PDF can't follow them.
            $links = [];
            if (preg_match_all('/href="(https?:[^"]+)"|src="(https?:[^"]+)"/i', $view, $m)) {
                foreach (array_unique(array_filter(array_merge($m[1], $m[2]))) as $link) {
                    $link = html_entity_decode($link);
                    if (strpos($link, $CFG->wwwroot . '/') !== 0) {
                        $links[] = $link;
                    }
                }
            }
            $identity = $pack->get_identity();
            $content = \report_evidencereporter\local\pdf_html::clean(
                $view,
                fn(string $t): string => $identity->text($t)
            );
            if (trim(strip_tags($content)) === '' && !$links) {
                continue;
            }
            $html .= '<p><strong>' . s($plugin->get_name()) . '</strong></p>' . $content;
            foreach ($links as $link) {
                $html .= '<p>' . s($link) . '</p>';
            }
        }
        return $html;
    }
}
