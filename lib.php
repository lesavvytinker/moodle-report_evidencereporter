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

/**
 * Library callbacks for Evidence Reporter.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use report_evidencereporter\local\terms;

/**
 * Add a link to the printable evidence summary on the user's profile, in the Reports section.
 *
 * @param core_user\output\myprofile\tree $tree
 * @param stdClass $user The profile being viewed
 * @param bool $iscurrentuser
 * @param stdClass|null $course
 * @return void
 */
function report_evidencereporter_myprofile_navigation(core_user\output\myprofile\tree $tree, $user, $iscurrentuser, $course) {
    if (!\core_competency\api::is_enabled() || isguestuser($user) || !isloggedin()) {
        return;
    }
    // Validations this person is a validator on, for them to confirm.
    if ($iscurrentuser && \report_evidencereporter\local\validation::for_validator((int) $user->id)) {
        $tree->add_node(new core_user\output\myprofile\node(
            'reports',
            'evidencereportermyvalidations',
            terms::str('myvalidations'),
            null,
            new moodle_url('/report/evidencereporter/myvalidations.php')
        ));
    }
    if (!\report_evidencereporter\local\summary::has_visible_evidence((int) $user->id)) {
        return;
    }
    $url = new moodle_url('/report/evidencereporter/print.php', ['userid' => $user->id]);
    $node = new core_user\output\myprofile\node(
        'reports',
        'evidencesummary',
        \report_evidencereporter\local\terms::get('summarytitle'),
        null,
        $url
    );
    $tree->add_node($node);
}

/**
 * Serve bulk downloads, only to the person who requested them.
 *
 * @param stdClass $course
 * @param stdClass|null $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool false if the file isn't found or isn't theirs
 */
function report_evidencereporter_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    global $USER;
    // The organisation logo set in the plugin's settings, shown on evidence summaries.
    if ($context->contextlevel == CONTEXT_SYSTEM && $filearea === 'logo') {
        require_login(null, false);
        array_shift($args);
        $filename = array_pop($args);
        $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
        $file = get_file_storage()->get_file($context->id, 'report_evidencereporter', 'logo', 0, $filepath, $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        send_stored_file($file, DAYSECS, 0, false, $options);
    }
    // Validator registers imported into a validation: for people who record validations.
    if ($context->contextlevel == CONTEXT_SYSTEM && $filearea === \report_evidencereporter\local\findings_import::FILEAREA) {
        require_login(null, false);
        require_capability(\report_evidencereporter\local\validation::CAPABILITY, $context);
        $itemid = (int) array_shift($args);
        $filename = array_pop($args);
        $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
        $file = get_file_storage()->get_file($context->id, 'report_evidencereporter', $filearea, $itemid, $filepath, $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        send_stored_file($file, 0, 0, true, $options);
    }
    // Supporting documents kept with a validation: for people who record validations, and its validators.
    if (
        $context->contextlevel == CONTEXT_SYSTEM
        && $filearea === \report_evidencereporter\local\validation_documents::FILEAREA
    ) {
        require_login(null, false);
        $itemid = (int) array_shift($args);
        if (!\report_evidencereporter\local\validation_documents::can_view($itemid, (int) $USER->id)) {
            return false;
        }
        $filename = array_pop($args);
        $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
        $file = get_file_storage()->get_file($context->id, 'report_evidencereporter', $filearea, $itemid, $filepath, $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        send_stored_file($file, 0, 0, true, $options);
    }
    // Files kept with a validator's confirmation: for people who record validations, and the validator themselves.
    if ($context->contextlevel == CONTEXT_SYSTEM && $filearea === \report_evidencereporter\local\validation::CONFIRM_FILEAREA) {
        global $DB;
        require_login(null, false);
        $itemid = (int) array_shift($args);
        $validator = $DB->get_record(\report_evidencereporter\local\validation::VALIDATORS, ['id' => $itemid]);
        if (
            !$validator || (!has_capability(\report_evidencereporter\local\validation::CAPABILITY, $context)
                && (int) $validator->userid !== (int) $USER->id)
        ) {
            return false;
        }
        $filename = array_pop($args);
        $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
        $file = get_file_storage()->get_file($context->id, 'report_evidencereporter', $filearea, $itemid, $filepath, $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        send_stored_file($file, 0, 0, true, $options);
    }
    // Bulk downloads and prepared archive downloads: only for whoever asked for them.
    $isarchive = $filearea === \report_evidencereporter\local\archives::DOWNLOADAREA;
    if (
        $context->contextlevel != CONTEXT_USER
        || ($filearea !== \report_evidencereporter\local\bulk::FILEAREA && !$isarchive)
    ) {
        return false;
    }
    require_login(null, false);
    if ($isarchive) {
        require_capability(\report_evidencereporter\local\archives::CAPABILITY, context_system::instance());
    }
    if ((int) $context->instanceid !== (int) $USER->id) {
        return false;
    }
    $itemid = (int) array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
    $file = get_file_storage()->get_file($context->id, 'report_evidencereporter', $filearea, $itemid, $filepath, $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }
    send_stored_file($file, 0, 0, true, $options);
}

/**
 * Add the "Assessment tool details" section to the settings of activities Evidence Reporter reads.
 *
 * @param moodleform_mod $formwrapper
 * @param MoodleQuickForm $mform
 */
function report_evidencereporter_coursemodule_standard_elements($formwrapper, $mform) {
    $cm = $formwrapper->get_coursemodule();
    $modname = $formwrapper->get_current()->modulename ?? ($cm->modname ?? '');
    \report_evidencereporter\local\tool_details::add_form_elements($mform, (string) $modname, $cm ? (int) $cm->id : 0);
    if ($modname === 'feedback') {
        \report_evidencereporter\local\feedback_surveys::add_form_elements(
            $mform,
            (int) $formwrapper->get_course()->id,
            $cm ? (int) $cm->id : 0
        );
    }
}

/**
 * Save the "Assessment tool details" section.
 *
 * @param stdClass $data
 * @param stdClass $course
 * @return stdClass
 */
function report_evidencereporter_coursemodule_edit_post_actions($data, $course) {
    \report_evidencereporter\local\tool_details::save_from_form($data);
    \report_evidencereporter\local\feedback_surveys::save_from_form($data);
    return $data;
}

/**
 * Add "Assessor guide", "Reasonable adjustments" and, on checklists and assignments, "Map items to competencies" or "Map
 * tasks to competencies" to the activity's navigation (the More menu).
 *
 * @param navigation_node $navigation
 * @param cm_info $cm
 */
function report_evidencereporter_extend_navigation_module($navigation, $cm) {
    if (\report_evidencereporter\local\assessor_guide::can_view($cm)) {
        $navigation->add(
            terms::str('assessorguide'),
            new moodle_url('/report/evidencereporter/assessorguide.php', ['cmid' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterassessorguide',
            new pix_icon('t/print', '')
        );
    }
    $context = context_module::instance($cm->id);
    if (
        \report_evidencereporter\local\reasonable_adjustments::available($cm)
        && has_any_capability(
            ['report/evidencereporter:viewadjustments', 'report/evidencereporter:manageadjustments'],
            $context
        )
    ) {
        // Reasonable adjustments are recorded with LLN on one page; earlier detailed adjustments stay linked from it.
        $navigation->add(
            get_string('declarations', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/declarations.php', ['cmid' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterdeclarations',
            new pix_icon('i/checked', '')
        );
    }
    // Checklists: map each item to the competencies it shows.
    if (
        $cm->modname === 'checklist'
        && \report_evidencereporter\local\checklist_mappings::is_available()
        && has_capability(\report_evidencereporter\local\checklist_mappings::CAPABILITY, context_course::instance($cm->course))
    ) {
        $navigation->add(
            get_string('clmap', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/checklistmap.php', ['cmid' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterchecklistmap',
            new pix_icon('i/competencies', '')
        );
    }
    // Assignments: map each task to the competencies it shows.
    if ($cm->modname === 'assign' && \report_evidencereporter\local\assignment_tasks::can_manage($context)) {
        $navigation->add(
            get_string('taskmap', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/taskmap.php', ['cmid' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereportertaskmap',
            new pix_icon('i/competencies', '')
        );
    }
    // Checklists: observe learners, tapping to mark a group or one learner.
    if (
        $cm->modname === 'checklist'
        && $cm instanceof cm_info
        && \report_evidencereporter\local\observations::can_observe($cm)
    ) {
        $navigation->add(
            terms::str('obstitle'),
            new moodle_url('/report/evidencereporter/observe.php', ['cmid' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterobserve',
            new pix_icon('i/checked', '')
        );
    }
}

/**
 * Add "Marking" to the course's reports, for those who mark, and "RA and LLN defaults" for those who set them.
 *
 * @param navigation_node $navigation
 * @param stdClass $course
 * @param context $context
 */
function report_evidencereporter_extend_navigation_course($navigation, $course, $context) {
    global $USER;
    $profile = terms::use_profile(terms::for_course((int) $course->id));
    if (has_capability('report/evidencereporter:marking', $context)) {
        $navigation->add(
            get_string('marking', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/marking.php', ['courseid' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereportermarking',
            new pix_icon('i/grades', '')
        );
    }
    if (\core_competency\api::is_enabled() && \report_evidencereporter\local\mapping_matrix::can_view($context)) {
        $navigation->add(
            get_string('mmtitle', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/mapping.php', ['courseid' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereportermapping',
            new pix_icon('i/report', '')
        );
    }
    if (\report_evidencereporter\local\signoff::can_sign_off($context) && \core_competency\api::is_enabled()) {
        $navigation->add(
            get_string('signoffunits', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/signoff.php', ['courseid' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereportersignoff',
            new pix_icon('i/checked', '')
        );
    }
    if (\report_evidencereporter\local\declaration_defaults::can_manage($context)) {
        $navigation->add(
            get_string('ddefs', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/defaults.php', ['contextid' => $context->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterdefaults',
            new pix_icon('i/settings', '')
        );
    }
    if (has_capability('report/evidencereporter:viewfeedback', $context)) {
        $navigation->add(
            get_string('feedbackreport', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/feedback.php', ['courseid' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterfeedback',
            new pix_icon('i/report', '')
        );
    }
    // Rollover check: for people who edit the course.
    if (has_capability('moodle/course:update', $context)) {
        $navigation->add(
            get_string('rollovertitle', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/rollover.php', ['courseid' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterrollover',
            new pix_icon('i/restore', '')
        );
    }
    // Appeals: staff who manage them, and learners who can lodge one.
    if (
        \report_evidencereporter\local\appeals::can_manage((int) $course->id)
        || has_capability('report/evidencereporter:lodgeappeal', $context)
    ) {
        $navigation->add(
            get_string('appeals', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/appeals.php', ['courseid' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterappeals',
            new pix_icon('i/flagged', '')
        );
    }
    // Work placements: staff who manage them, and learners who have one in the course.
    if (
        \report_evidencereporter\local\placements::can_manage((int) $course->id)
        || (has_capability('report/evidencereporter:logplacement', $context)
            && \report_evidencereporter\local\placements::for_course((int) $course->id, (int) $USER->id))
    ) {
        $navigation->add(
            get_string('plctitle', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/placement.php', ['courseid' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterplacements',
            new pix_icon('i/calendar', '')
        );
    }
    if (\report_evidencereporter\local\rule_outcomes::can_manage($context)) {
        $navigation->add(
            get_string('rules_title', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/rules.php', ['contextid' => $context->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterrules',
            new pix_icon('i/competencies', '')
        );
    }
    terms::use_profile($profile);
}

/**
 * Add "Assessment feedback" to a course category's menu, for feedback collated across its courses, and "RA and LLN
 * defaults" for those who set them.
 *
 * @param navigation_node $navigation
 * @param context_coursecat $context
 */
function report_evidencereporter_extend_navigation_category_settings($navigation, $context) {
    if (\report_evidencereporter\local\declaration_defaults::can_manage($context)) {
        $navigation->add(
            get_string('ddefs', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/defaults.php', ['contextid' => $context->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterdefaults',
            new pix_icon('i/settings', '')
        );
    }
    if (has_capability('report/evidencereporter:viewfeedback', $context)) {
        $navigation->add(
            get_string('feedbackreport', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/feedback.php', ['categoryid' => $context->instanceid]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterfeedback',
            new pix_icon('i/report', '')
        );
    }
    if (\report_evidencereporter\local\rule_outcomes::can_manage($context)) {
        $navigation->add(
            get_string('rules_title', 'report_evidencereporter'),
            new moodle_url('/report/evidencereporter/rules.php', ['contextid' => $context->id]),
            navigation_node::TYPE_SETTING,
            null,
            'evidencereporterrules',
            new pix_icon('i/competencies', '')
        );
    }
}

/**
 * Holding release was turned on or off: when on, assessments already graded are exempt (grades learners can see stay
 * visible); either way, the hourly task applies the change.
 */
function report_evidencereporter_releasehold_updated(): void {
    if (\report_evidencereporter\local\release_hold::enabled()) {
        \report_evidencereporter\local\release_hold::exempt_graded();
    }
}

/**
 * The "New competency rules" setting changed: links are counted from now.
 */
function report_evidencereporter_newrules_updated(): void {
    \report_evidencereporter\local\rule_outcomes::setting_changed();
}

/**
 * User preferences Evidence Reporter keeps.
 *
 * @return array
 */
function report_evidencereporter_user_preferences(): array {
    return [
        \report_evidencereporter\local\before_marking::PREFERENCE => [
            'type' => PARAM_BOOL,
            'null' => NULL_NOT_ALLOWED,
            'default' => 0,
            'permissioncallback' => [core_user::class, 'is_current_user'],
        ],
    ];
}
