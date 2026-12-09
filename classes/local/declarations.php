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
use context_course;
use context_module;
use stdClass;

/**
 * The assessor's reasonable adjustment (RA) and language, literacy and numeracy (LLN) answers for each learner in an
 * assessment: yes (with details), no, or not answered yet (null). A learner is "recorded" once both are answered.
 * Assessments that count toward the final grade are held from release until every learner is recorded (see
 * {@see release_hold}).
 *
 * Detailed adjustments (type, reason, approver) are still recorded on the Reasonable adjustments page; a learner with
 * one counts as RA "yes" until the assessor answers.
 *
 * Defaults set for the course or its categories (for everyone, or for one learner) answer RA and LLN wherever the
 * assessor hasn't (see {@see declaration_defaults}); when the learner is graded, they're written to the learner's record
 * with where they came from ({@see freeze_defaults()}).
 *
 * Attempts of one assessment share a record: activities in the same gradebook category, when it has no subcategories,
 * holds two or more activities, and either takes the highest grade or has every activity linked to the same
 * competencies. A learner recorded in one is recorded in all of them (the record carries over); a record is kept for a
 * later attempt only when its answers differ.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class declarations {
    /** @var string The table. */
    public const TABLE = 'report_evidencereporter_decl';

    /** @var array Per request: cmid => int[] the activities sharing its record. */
    private static array $groups = [];

    /** @var array Per request: cmid => int[] the activity's learners (for defaults). */
    private static array $learnerids = [];

    /**
     * Can RA and LLN be recorded in this activity? Wherever reasonable adjustments can.
     *
     * @param cm_info $cm
     * @return bool
     */
    public static function available(cm_info $cm): bool {
        return reasonable_adjustments::available($cm);
    }

    /**
     * Are both RA and LLN answered in this record?
     *
     * @param stdClass|null $record
     * @return bool
     */
    public static function is_complete(?stdClass $record): bool {
        return $record !== null && $record->ra !== null && $record->lln !== null;
    }

    /**
     * The learners who need RA and LLN recorded in an activity: enrolled, active, gradable in the course and able to
     * access the activity.
     *
     * @param cm_info $cm
     * @param int $groupid Only this group (0: everyone)
     * @return stdClass[] userid => user (names)
     */
    public static function get_learners(cm_info $cm, int $groupid = 0): array {
        $fields = 'u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename';
        $users = get_enrolled_users(
            context_course::instance($cm->course),
            'moodle/competency:coursecompetencygradable',
            $groupid,
            $fields,
            'u.lastname, u.firstname',
            0,
            0,
            true
        );
        if ($users && !empty($cm->availability)) {
            $info = new \core_availability\info_module($cm);
            $users = $info->filter_user_list($users);
        }
        return $users;
    }

    /**
     * May the current user see this learner in this activity? Not when the activity uses separate groups and they share
     * no group (in the activity's grouping), unless they may access all groups.
     *
     * @param cm_info $cm
     * @param int $userid
     * @return bool
     */
    public static function can_see_learner(cm_info $cm, int $userid): bool {
        global $USER;
        if (
            groups_get_activity_groupmode($cm) != SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', context_module::instance($cm->id))
        ) {
            return true;
        }
        $mine = array_keys(groups_get_all_groups($cm->course, $USER->id, $cm->groupingid));
        $theirs = array_keys(groups_get_all_groups($cm->course, $userid, $cm->groupingid));
        return (bool) array_intersect($mine, $theirs);
    }

    /**
     * An activity's answers, by learner.
     *
     * @param int $cmid
     * @return stdClass[] userid => record
     */
    public static function get_for_activity(int $cmid): array {
        global $DB;
        $result = [];
        foreach ($DB->get_records(self::TABLE, ['cmid' => $cmid]) as $record) {
            $result[(int) $record->userid] = $record;
        }
        return $result;
    }

    /**
     * The activities that share this one's record (itself included, first): attempts of one assessment, in one gradebook
     * category (see the class description). Otherwise just this activity.
     *
     * @param cm_info $cm
     * @return int[] cmids, in course order
     */
    public static function get_group(cm_info $cm): array {
        global $CFG, $DB;
        $cmid = (int) $cm->id;
        if (!PHPUNIT_TEST && isset(self::$groups[$cmid])) {
            return self::$groups[$cmid];
        }
        require_once($CFG->libdir . '/gradelib.php');
        $group = [$cmid];
        $items = release_hold::get_grade_items($cm);
        usort($items, fn($a, $b) => (int) $a->itemnumber <=> (int) $b->itemnumber);
        $item = $items[0] ?? null;
        $category = $item && $item->categoryid ? \grade_category::fetch(['id' => $item->categoryid]) : null;
        if ($category && !empty($category->parent) && !\grade_category::fetch_all(['parent' => $category->id])) {
            $modinfo = get_fast_modinfo($cm->course, -1);
            $members = [];
            foreach (\grade_item::fetch_all(['categoryid' => $category->id, 'itemtype' => 'mod']) ?: [] as $other) {
                foreach ($modinfo->get_instances_of((string) $other->itemmodule) as $othercm) {
                    if (
                        (int) $othercm->instance === (int) $other->iteminstance && !$othercm->deletioninprogress
                            && reasonable_adjustments::supports($othercm->modname)
                    ) {
                        $members[(int) $othercm->id] = $othercm;
                    }
                }
            }
            if (count($members) >= 2 && isset($members[$cmid])) {
                $shared = (int) $category->aggregation === GRADE_AGGREGATE_MAX;
                if (!$shared) {
                    [$insql, $params] = $DB->get_in_or_equal(array_keys($members), SQL_PARAMS_NAMED, 'dgm');
                    $sets = [];
                    $links = $DB->get_records_select(
                        'competency_modulecomp',
                        "cmid {$insql}",
                        $params,
                        '',
                        'id, cmid, competencyid'
                    );
                    foreach ($links as $link) {
                        $sets[(int) $link->cmid][] = (int) $link->competencyid;
                    }
                    $keys = [];
                    foreach (array_keys($members) as $memberid) {
                        $set = array_unique($sets[$memberid] ?? []);
                        sort($set);
                        $keys[] = implode(',', $set);
                    }
                    $shared = count(array_unique($keys)) === 1 && $keys[0] !== '';
                }
                if ($shared) {
                    $order = array_flip(array_keys($modinfo->get_cms()));
                    $ids = array_keys($members);
                    usort($ids, fn($a, $b) => ($order[$a] ?? 0) <=> ($order[$b] ?? 0));
                    $group = array_merge([$cmid], array_values(array_diff($ids, [$cmid])));
                }
            }
        }
        return self::$groups[$cmid] = $group;
    }

    /**
     * Each learner's answers that apply in an activity: its own record, or else one carried over from another attempt
     * sharing its record (the most recently saved).
     *
     * Then defaults for the course and its categories answer whatever is still unanswered (see
     * {@see declaration_defaults}), for the activity's learners and any learners asked for.
     *
     * @param cm_info $cm
     * @param int[] $alsousers Learners to include even if they aren't among the activity's current learners
     * @return stdClass[] userid => record, with carriedfrom (cmid, 0 for its own) and carriedname; answers from a
     *                    default have defaultra / defaultlln (where it came from, in words)
     */
    public static function get_effective(cm_info $cm, array $alsousers = []): array {
        global $DB;
        $group = self::get_group($cm);
        $result = [];
        foreach (self::get_for_activity((int) $cm->id) as $userid => $record) {
            $record->carriedfrom = 0;
            $record->carriedname = '';
            $result[$userid] = $record;
        }
        if (count($group) > 1) {
            $others = array_slice($group, 1);
            [$insql, $params] = $DB->get_in_or_equal($others, SQL_PARAMS_NAMED, 'dge');
            $modinfo = get_fast_modinfo($cm->course, -1);
            $select = "cmid {$insql} AND ra IS NOT NULL AND lln IS NOT NULL";
            foreach ($DB->get_records_select(self::TABLE, $select, $params, 'timemodified DESC, id DESC') as $record) {
                $userid = (int) $record->userid;
                if (isset($result[$userid])) {
                    continue;
                }
                $record->carriedfrom = (int) $record->cmid;
                $record->carriedname = $modinfo->get_cm((int) $record->cmid)->get_formatted_name();
                $result[$userid] = $record;
            }
        }
        $result = self::apply_defaults($cm, $result, $alsousers);
        // A detailed reasonable adjustment recorded for the learner here answers RA: Yes, described by that record, so
        // the assessor isn't asked again. It also beats a default "no adjustment", which wasn't about this assessment.
        foreach (reasonable_adjustments::get_for_activity((int) $cm->id) as $userid => $adjustments) {
            $record = $result[$userid] ?? null;
            if ($record && (int) $record->ra === 0 && $record->ra !== null && empty($record->defaultra)) {
                continue;
            }
            if ($record && !empty($record->defaultra)) {
                unset($record->defaultra);
                $record->radetails = '';
            }
            if ($record && $record->ra !== null && trim((string) $record->radetails) !== '') {
                continue;
            }
            $latest = end($adjustments);
            $text = reasonable_adjustments::to_text(reasonable_adjustments::format($adjustments), false, '; ');
            if (!$record) {
                $record = (object) ['id' => 0, 'cmid' => (int) $cm->id, 'userid' => (int) $userid, 'lln' => null,
                    'llndetails' => '', 'usermodified' => (int) $latest->usermodified,
                    'timemodified' => (int) $latest->timemodified, 'carriedfrom' => 0, 'carriedname' => ''];
            }
            $record->ra = 1;
            $record->radetails = $text;
            $record->fromadjustment = true;
            $result[(int) $userid] = $record;
        }
        return $result;
    }

    /**
     * Fill in RA and LLN from defaults wherever a learner's answers here (own or carried over) don't answer them.
     *
     * @param cm_info $cm
     * @param stdClass[] $result userid => record (own or carried)
     * @param int[] $alsousers Learners to include beyond the activity's current learners
     * @return stdClass[] userid => record
     */
    private static function apply_defaults(cm_info $cm, array $result, array $alsousers = []): array {
        $defaults = declaration_defaults::for_course((int) $cm->course);
        if (!$defaults->any) {
            return $result;
        }
        if (PHPUNIT_TEST || !isset(self::$learnerids[(int) $cm->id])) {
            self::$learnerids[(int) $cm->id] = array_map('intval', array_keys(self::get_learners($cm)));
        }
        $userids = array_unique(array_merge(
            self::$learnerids[(int) $cm->id],
            array_map('intval', array_keys($result)),
            array_map('intval', $alsousers)
        ));
        foreach ($userids as $userid) {
            $record = $result[$userid] ?? null;
            if (self::is_complete($record)) {
                continue;
            }
            $resolved = declaration_defaults::resolve($defaults, $userid);
            foreach (['ra', 'lln'] as $field) {
                if (($record && $record->$field !== null) || !isset($resolved[$field])) {
                    continue;
                }
                $default = $resolved[$field];
                if (!$record) {
                    $record = (object) ['id' => 0, 'cmid' => (int) $cm->id, 'userid' => $userid, 'ra' => null,
                        'radetails' => '', 'lln' => null, 'llndetails' => '', 'rasource' => '', 'llnsource' => '',
                        'usermodified' => (int) $default->record->usermodified,
                        'timemodified' => (int) $default->record->timemodified, 'carriedfrom' => 0, 'carriedname' => ''];
                }
                $record->$field = $default->value;
                $record->{$field . 'details'} = $default->details;
                $record->{'default' . $field} = $default->text;
            }
            if ($record) {
                $result[$userid] = $record;
            }
        }
        return $result;
    }

    /**
     * The learner was graded here: write the answers that came from a default to their record, with where they came
     * from, so a later change to the default doesn't change what applied when the work was judged.
     *
     * @param cm_info $cm
     * @param int $userid
     * @return bool Whether anything was written
     */
    public static function freeze_defaults(cm_info $cm, int $userid): bool {
        global $DB;
        $effective = self::get_effective($cm, [$userid])[$userid] ?? null;
        if (!$effective || (empty($effective->defaultra) && empty($effective->defaultlln))) {
            return false;
        }
        $old = self::get((int) $cm->id, $userid);
        $now = time();
        $record = $old ?: (object) ['cmid' => (int) $cm->id, 'userid' => $userid, 'ra' => null, 'radetails' => '',
            'lln' => null, 'llndetails' => '', 'rasource' => '', 'llnsource' => '', 'timecreated' => $now];
        $usermodified = 0;
        foreach (['ra', 'lln'] as $field) {
            if (empty($effective->{'default' . $field})) {
                continue;
            }
            $record->$field = (int) $effective->$field;
            $record->{$field . 'details'} = (string) $effective->{$field . 'details'};
            $record->{$field . 'source'} = (string) $effective->{'default' . $field};
            $usermodified = $usermodified ?: (int) $effective->usermodified;
        }
        // Recorded by whoever set the default; when, is when it was written here.
        $record->usermodified = $old ? ((int) $old->usermodified ?: $usermodified) : $usermodified;
        $record->timemodified = $now;
        if ($old) {
            $DB->update_record(self::TABLE, $record);
        } else {
            $record->id = $DB->insert_record(self::TABLE, $record);
        }
        \report_evidencereporter\event\declaration_saved::create([
            'objectid' => $record->id,
            'context' => context_module::instance($cm->id),
            'relateduserid' => $userid,
            'other' => ['ra' => $record->ra, 'lln' => $record->lln, 'fromdefault' => true],
        ])->trigger();
        return true;
    }

    /**
     * One learner's answers in an activity.
     *
     * @param int $cmid
     * @param int $userid
     * @return stdClass|null
     */
    public static function get(int $cmid, int $userid): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['cmid' => $cmid, 'userid' => $userid]) ?: null;
    }

    /**
     * Learners still to record in an activity.
     *
     * @param cm_info $cm
     * @return int[] userids
     */
    public static function get_outstanding(cm_info $cm): array {
        $recorded = self::get_effective($cm);
        return array_values(array_filter(
            array_map('intval', array_keys(self::get_learners($cm))),
            fn($userid) => !self::is_complete($recorded[$userid] ?? null)
        ));
    }

    /**
     * Read submitted Yes and No ticks (ra_yes, ra_no, lln_yes, lln_no) and details (radetails, llndetails), keyed by row.
     *
     * @param int[] $keys The rows to read
     * @return array [answers (key => see {@see validate()}), errors (key => field => message: both Yes and No ticked)]
     */
    public static function from_request(array $keys): array {
        $ticks = [];
        foreach (['ra_yes', 'ra_no', 'lln_yes', 'lln_no'] as $name) {
            $ticks[$name] = optional_param_array($name, [], PARAM_BOOL);
        }
        $details = ['ra' => optional_param_array('radetails', [], PARAM_TEXT),
            'lln' => optional_param_array('llndetails', [], PARAM_TEXT)];
        $answers = [];
        $errors = [];
        foreach ($keys as $key) {
            $answer = [];
            foreach (['ra', 'lln'] as $field) {
                $yes = !empty($ticks[$field . '_yes'][$key]);
                $no = !empty($ticks[$field . '_no'][$key]);
                // Yes, No, or not answered (neither ticked): only what's answered is saved.
                $answer[$field] = $yes && !$no ? true : ($no && !$yes ? false : null);
                $answer[$field . 'details'] = (string) ($details[$field][$key] ?? '');
                if ($yes && $no) {
                    $errors[$key][$field] = get_string('declbothticked', 'report_evidencereporter');
                }
            }
            $answers[$key] = $answer;
        }
        return [$answers, array_replace_recursive(self::validate($answers), $errors)];
    }

    /**
     * One row of the RA and LLN table, for the template (see declarations_table).
     *
     * @param cm_info $cm
     * @param int $key The row's key (a learner's or an activity's id)
     * @param string $name The row's label
     * @param bool $canedit
     * @param stdClass|null $record The learner's answers here (see {@see get_effective()})
     * @param stdClass[] $adjustments The learner's detailed adjustments here
     * @param array|null $posted Answers just submitted (shown again when they had errors)
     * @param array $errors field => message
     * @param string $suggestion Moodle's own override or extension for the learner, as a hint for RA
     * @return array
     */
    public static function export_row(
        cm_info $cm,
        int $key,
        string $name,
        bool $canedit,
        ?stdClass $record,
        array $adjustments,
        ?array $posted = null,
        array $errors = [],
        string $suggestion = ''
    ): array {
        $formatted = reasonable_adjustments::format($adjustments);
        $itemstext = $formatted ? reasonable_adjustments::to_text($formatted, false, '; ') : '';
        if ($posted !== null) {
            $answer = $posted;
        } else if ($record) {
            $answer = ['ra' => $record->ra === null ? null : (bool) $record->ra, 'radetails' => (string) $record->radetails,
                'lln' => $record->lln === null ? null : (bool) $record->lln, 'llndetails' => (string) $record->llndetails];
        } else {
            // Not answered yet: nothing ticked. A detailed adjustment is offered as the details, should RA be Yes.
            $answer = ['ra' => null, 'radetails' => $itemstext, 'lln' => null, 'llndetails' => ''];
        }
        $complete = self::is_complete($record);
        return [
            'key' => $key,
            'name' => $name,
            'canedit' => $canedit,
            'recorded' => $complete,
            'partly' => $record && !$complete,
            // The carried-over note is shown on its own line.
            'recordedtext' => $complete && empty($record->defaultra) && empty($record->defaultlln)
                ? self::recorded_text((object) (['carriedname' => ''] + (array) $record)) : '',
            'carried' => $record && !empty($record->carriedfrom) ? $record->carriedname : '',
            // Answers from a default: shown with where they came from; the assessor changes them only if this item
            // was different.
            'defaulttext' => $record && (!empty($record->defaultra) || !empty($record->defaultlln))
                ? implode(' ', self::source_texts($record)) : '',
            // RA answered by a detailed adjustment: shown, not asked again.
            'rafromadjustment' => !empty($record->fromadjustment),
            'ralocked' => !$canedit || !empty($record->fromadjustment),
            'suggestion' => $record && $record->ra !== null ? '' : $suggestion,
            'rayes' => $answer['ra'] === true,
            'rano' => $answer['ra'] === false,
            'radetails' => $answer['radetails'],
            'raerror' => $errors['ra'] ?? '',
            'llnyes' => $answer['lln'] === true,
            'llnno' => $answer['lln'] === false,
            'llndetails' => $answer['llndetails'],
            'llnerror' => $errors['lln'] ?? '',
            'adjustments' => $itemstext,
            'adjustmentsurl' => (new \moodle_url('/report/evidencereporter/adjustments.php', ['cmid' => $cm->id]))->out(false),
            'held' => false,
            'url' => null,
        ];
    }

    /**
     * Check answers before saving.
     *
     * @param array $answers userid => ['ra' => true (yes), false (no) or null (not answered), 'radetails' => string,
     *                       'lln' => as ra, 'llndetails' => string]
     * @return array userid => ['ra' => error, 'lln' => error] for answers that are "yes" without details
     */
    public static function validate(array $answers): array {
        $errors = [];
        foreach ($answers as $userid => $answer) {
            foreach (['ra', 'lln'] as $field) {
                if (($answer[$field] ?? null) === true && trim((string) ($answer[$field . 'details'] ?? '')) === '') {
                    $errors[$userid][$field] = get_string('decl' . $field . 'detailsrequired', 'report_evidencereporter');
                }
            }
        }
        return $errors;
    }

    /**
     * Save answers for learners in an activity (each saved learner is then recorded), then update the release hold.
     *
     * @param cm_info $cm
     * @param array $answers See {@see validate()}; must be valid
     * @return int How many learners' answers changed
     */
    public static function save(cm_info $cm, array $answers): int {
        global $DB, $USER;
        $existing = self::get_for_activity((int) $cm->id);
        $effective = self::get_effective($cm);
        $context = context_module::instance($cm->id);
        $changed = 0;
        $now = time();
        foreach ($answers as $userid => $answer) {
            $userid = (int) $userid;
            $old = $existing[$userid] ?? null;
            $record = (object) ['cmid' => (int) $cm->id, 'userid' => $userid, 'usermodified' => (int) $USER->id,
                'timemodified' => $now];
            foreach (['ra', 'lln'] as $field) {
                $value = $answer[$field] ?? null;
                if ($value === null) {
                    // Not answered here: keep what was recorded before, if anything.
                    $record->$field = $old ? $old->$field : null;
                    $record->{$field . 'details'} = $old ? (string) $old->{$field . 'details'} : '';
                    $record->{$field . 'source'} = $old ? (string) $old->{$field . 'source'} : '';
                } else if (self::unchanged_default($old, $effective[$userid] ?? null, $field, $value, $answer)) {
                    // Saved unchanged from a default: leave it to the default (it's written here when graded).
                    $record->$field = $old ? $old->$field : null;
                    $record->{$field . 'details'} = $old ? (string) $old->{$field . 'details'} : '';
                    $record->{$field . 'source'} = $old ? (string) $old->{$field . 'source'} : '';
                } else {
                    $record->$field = $value ? 1 : 0;
                    $record->{$field . 'details'} = $value ? trim((string) ($answer[$field . 'details'] ?? '')) : '';
                    // The assessor's own answer.
                    $record->{$field . 'source'} = '';
                    if ($field === 'ra' && $value && $record->radetails === '' && !empty($effective[$userid]->fromadjustment)) {
                        $record->radetails = (string) $effective[$userid]->radetails;
                    }
                }
            }
            if ($record->ra === null && $record->lln === null) {
                // Nothing answered: nothing to record.
                continue;
            }
            $carried = !$old && !empty($effective[$userid]->carriedfrom) ? $effective[$userid] : null;
            if ($carried && self::same($carried, $record)) {
                // The same as the attempt it carries over from: nothing new to keep.
                continue;
            }
            if ($old) {
                if (self::same($old, $record)) {
                    continue;
                }
                $record->id = (int) $old->id;
                $DB->update_record(self::TABLE, $record);
            } else {
                $record->timecreated = $now;
                $record->id = $DB->insert_record(self::TABLE, $record);
            }
            $changed++;
            \report_evidencereporter\event\declaration_saved::create([
                'objectid' => $record->id,
                'context' => $context,
                'relateduserid' => $userid,
                'other' => ['ra' => $record->ra, 'lln' => $record->lln],
            ])->trigger();
        }
        $modinfo = get_fast_modinfo($cm->course, -1);
        foreach (self::get_group($cm) as $groupcmid) {
            release_hold::update($modinfo->get_cm($groupcmid));
        }
        return $changed;
    }

    /**
     * Is this answer just the default, saved unchanged (and nothing of the assessor's own recorded for it here)?
     *
     * @param stdClass|null $old The learner's own record here
     * @param stdClass|null $effective The learner's effective answers here
     * @param string $field ra or lln
     * @param bool $value The answer given
     * @param array $answer The answer, with details
     * @return bool
     */
    private static function unchanged_default(
        ?stdClass $old,
        ?stdClass $effective,
        string $field,
        bool $value,
        array $answer
    ): bool {
        if (($old && $old->$field !== null) || !$effective || empty($effective->{'default' . $field})) {
            return false;
        }
        return (int) $value === (int) $effective->$field
            && trim((string) ($answer[$field . 'details'] ?? '')) === trim((string) $effective->{$field . 'details'});
    }

    /**
     * Do two records give the same answers?
     *
     * @param stdClass $a
     * @param stdClass $b
     * @return bool
     */
    private static function same(stdClass $a, stdClass $b): bool {
        $value = fn($v) => $v === null ? null : (int) $v;
        return $value($a->ra) === $value($b->ra) && trim((string) $a->radetails) === trim((string) $b->radetails)
            && $value($a->lln) === $value($b->lln) && trim((string) $a->llndetails) === trim((string) $b->llndetails)
            && (string) ($a->rasource ?? '') === (string) ($b->rasource ?? '')
            && (string) ($a->llnsource ?? '') === (string) ($b->llnsource ?? '');
    }

    /**
     * Remove an activity's answers (when it's deleted).
     *
     * @param int $cmid
     */
    public static function delete_for_activity(int $cmid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['cmid' => $cmid]);
    }

    /**
     * The LLN line for a learner in an assessment.
     *
     * @param stdClass|null $record
     * @return stdClass recorded (bool), yes (bool), text ("No LLN support needed", the details, or "Not recorded")
     */
    public static function lln_line(?stdClass $record): stdClass {
        if (!$record || $record->lln === null) {
            return (object) ['recorded' => false, 'yes' => false,
                'text' => get_string('declnotrecorded', 'report_evidencereporter')];
        }
        return (object) ['recorded' => true, 'yes' => (bool) $record->lln,
            'text' => $record->lln ? (string) $record->llndetails : self::lln_none_text()];
    }

    /**
     * The RA line for a learner in an assessment with no detailed adjustment.
     *
     * @param stdClass|null $record
     * @return stdClass recorded (bool), text ("No adjustment needed", or "Not recorded")
     */
    public static function ra_line(?stdClass $record): stdClass {
        if (!$record || $record->ra === null) {
            return (object) ['recorded' => false, 'text' => get_string('declnotrecorded', 'report_evidencereporter')];
        }
        return (object) ['recorded' => true, 'text' => $record->ra
            ? get_string('rayesnodetails', 'report_evidencereporter') : self::ra_none_text()];
    }

    /**
     * What the summary says when the assessor recorded that no reasonable adjustment was needed (site setting).
     *
     * @return string
     */
    public static function ra_none_text(): string {
        $text = trim((string) get_config('report_evidencereporter', 'ranonetext'));
        return $text !== '' ? $text : get_string('ranone', 'report_evidencereporter');
    }

    /**
     * What the summary says when the assessor recorded that no LLN support was needed (site setting).
     *
     * @return string
     */
    public static function lln_none_text(): string {
        $text = trim((string) get_config('report_evidencereporter', 'llnnonetext'));
        return $text !== '' ? $text : get_string('llnnone', 'report_evidencereporter');
    }

    /**
     * For one sampled judgement: the learner's answers in that course's activities linked to the unit or anything under
     * it.
     *
     * @param int $userid
     * @param int $courseid
     * @param int $unitid
     * @param identity|null $identity
     * @return stdClass ra (adjustment lines, see {@see ra_item()}, for activities whose RA is yes), lln (one line per
     *                  activity: "Activity: No LLN support needed / details / Not recorded"), cmids (the activities),
     *                  ranotrecorded (activities where RA isn't recorded)
     */
    public static function for_judgement(int $userid, int $courseid, int $unitid, ?identity $identity = null): stdClass {
        global $DB;
        $result = (object) ['ra' => [], 'lln' => '', 'cmids' => [], 'ranotrecorded' => []];
        $sql = "SELECT DISTINCT mc.cmid
                  FROM {competency_modulecomp} mc
                  JOIN {competency} c ON c.id = mc.competencyid
                  JOIN {course_modules} cm ON cm.id = mc.cmid AND cm.course = :courseid
                 WHERE cm.deletioninprogress = 0
                   AND (c.id = :unitid OR " . $DB->sql_like('c.path', ':path') . ")";
        $cmids = $DB->get_fieldset_sql($sql, ['courseid' => $courseid, 'unitid' => $unitid, 'path' => '%/' . $unitid . '/%']);
        if (!$cmids) {
            return $result;
        }
        $modinfo = get_fast_modinfo($courseid, -1);
        $lines = [];
        $cms = [];
        foreach ($cmids as $cmid) {
            $cms[] = $modinfo->get_cm((int) $cmid);
        }
        $order = array_flip(array_keys($modinfo->get_cms()));
        usort($cms, fn($a, $b) => ($order[$a->id] ?? 0) <=> ($order[$b->id] ?? 0));
        foreach ($cms as $cm) {
            if (!self::available($cm) || !reasonable_adjustments::can_view(context_module::instance($cm->id), $userid)) {
                continue;
            }
            $result->cmids[] = (int) $cm->id;
            $record = self::get_effective($cm, [$userid])[$userid] ?? null;
            if ($record && $record->ra && trim((string) $record->radetails) !== '') {
                $result->ra[(int) $cm->id] = self::ra_item($record, $cm, $identity);
            }
            if (!$record || $record->ra === null) {
                $result->ranotrecorded[] = (int) $cm->id;
            }
            $lines[] = $cm->get_formatted_name() . ': ' . self::lln_line($record)->text;
        }
        $result->lln = implode("\n", $lines);
        return $result;
    }

    /**
     * When and by whom a learner's RA and LLN were recorded, e.g. "Recorded 27/11/2026, 14:05 by Tia Teacher".
     *
     * @param stdClass $record
     * @param identity|null $identity Redaction for staff names
     * @return string
     */
    public static function recorded_text(stdClass $record, ?identity $identity = null): string {
        $recorder = $record->usermodified ? \core_user::get_user($record->usermodified) : null;
        $name = $recorder ? fullname($recorder) : '';
        $text = get_string('declrecordedon', 'report_evidencereporter', (object) [
            'date' => dates::datetime((int) $record->timemodified),
            'by' => $identity ? $identity->staff($name) : $name,
        ]);
        if (!empty($record->carriedname)) {
            $text .= ' ' . get_string('declcarriedshort', 'report_evidencereporter', $record->carriedname);
        }
        $sources = self::source_texts($record);
        if ($sources) {
            // Answers that came from a default say so, instead of "Recorded ... by" for those.
            $fromdefaultonly = (int) ($record->id ?? 0) === 0 && (isset($sources['both']) || count($sources) === 2);
            $text = $fromdefaultonly ? implode(' ', $sources) : $text . ' ' . implode(' ', $sources);
        }
        return $text;
    }

    /**
     * Where RA and LLN came from, when from a default (live or written at grading), e.g. "RA: Course default for
     * everyone, set ... by ...: No adjustments identified at enrolment".
     *
     * @param stdClass $record
     * @return string[] 'ra' / 'lln' => text
     */
    public static function source_texts(stdClass $record): array {
        $texts = [];
        foreach (['ra' => 'RA', 'lln' => 'LLN'] as $field => $label) {
            $source = (string) ($record->{'default' . $field} ?? '');
            if ($source === '') {
                $source = (string) ($record->{$field . 'source'} ?? '');
            }
            if ($source !== '') {
                $texts[$field] = get_string(
                    'ddeffrom',
                    'report_evidencereporter',
                    (object) ['field' => $label, 'source' => $source]
                );
            }
        }
        // The same default for both: say it once.
        $rasource = (string) ($record->defaultra ?? '') ?: (string) ($record->rasource ?? '');
        $llnsource = (string) ($record->defaultlln ?? '') ?: (string) ($record->llnsource ?? '');
        if (count($texts) === 2 && $rasource === $llnsource) {
            return ['both' => get_string(
                'ddeffrom',
                'report_evidencereporter',
                (object) ['field' => get_string('ddefraandlln', 'report_evidencereporter'), 'source' => $rasource]
            )];
        }
        return $texts;
    }

    /**
     * The RA answer as an adjustment line, for learners with no detailed adjustment recorded.
     *
     * @param stdClass $record
     * @param cm_info $cm
     * @param identity|null $identity
     * @return stdClass Like {@see reasonable_adjustments::format()}
     */
    public static function ra_item(stdClass $record, cm_info $cm, ?identity $identity = null): stdClass {
        $recorder = $record->usermodified ? \core_user::get_user($record->usermodified) : null;
        $name = $recorder ? fullname($recorder) : '';
        return (object) [
            'id' => 0,
            'cmid' => (int) $cm->id,
            'activity' => $cm->get_formatted_name(),
            'type' => get_string('declratype', 'report_evidencereporter'),
            'details' => (string) $record->radetails,
            'reason' => '',
            'hasreason' => false,
            'approvedby' => '',
            'recordedby' => $identity ? $identity->staff($name) : $name,
            'recorded' => dates::datetime((int) $record->timemodified),
            'source' => '',
        ];
    }
}
