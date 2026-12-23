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
 * Competency rules: set what happens on course and activity completion to Do nothing, for a course or a whole category.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use report_evidencereporter\local\rule_outcomes;
use report_evidencereporter\local\terms;
use report_evidencereporter\output\sticky_table;

$contextid = required_param('contextid', PARAM_INT);
$context = context::instance_by_id($contextid, MUST_EXIST);
if ($context instanceof context_course) {
    $course = get_course($context->instanceid);
    require_login($course, false);
    terms::use_course((int) $course->id);
    $name = format_string($course->fullname, true, ['context' => $context]);
} else if ($context instanceof context_coursecat) {
    require_login();
    $category = core_course_category::get($context->instanceid, MUST_EXIST, true);
    $PAGE->set_category_by_id($category->id);
    $name = $category->get_formatted_name();
} else {
    throw new moodle_exception('invalidcontext');
}
if (!rule_outcomes::can_manage($context)) {
    require_capability(rule_outcomes::CAPABILITY, $context);
    throw new moodle_exception('competenciesarenotenabled', 'core_competency');
}
$str = fn($key, $a = null) => terms::str($key, $a);
$url = new moodle_url('/report/evidencereporter/rules.php', ['contextid' => $context->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout($context instanceof context_course ? 'incourse' : 'admin');
$PAGE->set_title($str('rules_title'));
$PAGE->set_heading($name);
$courseids = rule_outcomes::courses($context);

if (optional_param('confirm', 0, PARAM_BOOL) && confirm_sesskey()) {
    $changed = rule_outcomes::set_none($courseids, optional_param('activities', 0, PARAM_BOOL));
    redirect($url, $str('rules_done', $changed), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($str('rules_title'));
echo html_writer::tag('p', s($str('rules_intro')));

$counts = rule_outcomes::counts($courseids);
$names = rule_outcomes::outcome_names();
$table = new html_table();
$table->attributes['class'] = 'generaltable';
$table->head = array_merge([''], array_values($names));
foreach (['course' => $str('rules_courselinks'), 'activity' => $str('rules_activitylinks')] as $kind => $label) {
    $table->data[] = array_merge([$label], array_values($counts[$kind]));
}
if ($context instanceof context_coursecat) {
    echo html_writer::tag('p', s($str('rules_coursecount', count($courseids))));
}
echo sticky_table::render($table);

$notnone = fn($kind) => array_sum($counts[$kind]) - $counts[$kind][\core_competency\course_competency::OUTCOME_NONE];
if ($notnone('course') || $notnone('activity')) {
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'confirm', 'value' => 1]);
    echo html_writer::div(
        html_writer::checkbox(
            'activities',
            1,
            true,
            ' ' . $str('rules_alsoactivities', $notnone('activity')),
            ['id' => 'rules-activities']
        ),
        'mb-3'
    );
    echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary',
        'value' => $str('rules_setnone')]);
    echo html_writer::end_tag('form');
} else {
    echo $OUTPUT->notification($str('rules_allnone'), 'success');
}

$setting = get_config('report_evidencereporter', 'newrules') ?: rule_outcomes::NEW_COURSE;
echo html_writer::tag(
    'p',
    s($str('rules_newnote', rule_outcomes::setting_choices()[$setting] ?? '')),
    ['class' => 'mt-4 text-muted']
);
echo $OUTPUT->footer();
