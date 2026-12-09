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

use context;
use context_course;
use context_coursecat;
use stdClass;

/**
 * Default RA and LLN answers, set for a course or a course category, for everyone or for one learner. They apply to
 * every assessment below until the assessor records something different for an item.
 *
 * Which default applies, for each of RA and LLN separately (the first that answers it):
 * 1. set for the learner in the course, then in its category, then each parent category up to the top;
 * 2. set for everyone in the course, then in its category, then each parent category up to the top.
 * A learner's own default always beats a default for everyone, wherever each is set.
 *
 * Defaults are live until the learner is graded in an assessment: then the answers that came from a default are
 * written to the learner's record there (with where they came from, in words), so later changes to the default don't
 * rewrite what applied when the work was judged.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class declaration_defaults {
    /** @var string The table. */
    public const TABLE = 'report_evidencereporter_ddef';

    /** @var array Per request: courseid => defaults, see {@see for_course()}. */
    private static array $cache = [];

    /**
     * Forget cached defaults (after a change, and between tests).
     */
    public static function reset_cache(): void {
        self::$cache = [];
    }

    /**
     * The contexts whose defaults apply in a course, most specific first: the course, then its category and each
     * parent category up to the top.
     *
     * @param int $courseid
     * @return context[] contextid => context
     */
    public static function get_chain(int $courseid): array {
        $coursecontext = context_course::instance($courseid);
        $chain = [(int) $coursecontext->id => $coursecontext];
        foreach (array_reverse($coursecontext->get_parent_context_ids()) as $id) {
            $context = context::instance_by_id($id, IGNORE_MISSING);
            if ($context && $context->contextlevel == CONTEXT_COURSECAT) {
                $chain[(int) $context->id] = $context;
            }
        }
        return $chain;
    }

    /**
     * The contexts above a category or course whose defaults apply to it (not including itself), most specific first.
     *
     * @param context $context A course or category context
     * @return context[] contextid => context
     */
    public static function get_parents(context $context): array {
        $parents = [];
        foreach (array_reverse($context->get_parent_context_ids()) as $id) {
            $parent = context::instance_by_id($id, IGNORE_MISSING);
            if ($parent && $parent->contextlevel == CONTEXT_COURSECAT) {
                $parents[(int) $parent->id] = $parent;
            }
        }
        return $parents;
    }

    /**
     * Every default that applies in a course.
     *
     * @param int $courseid
     * @return stdClass chain (context[], most specific first), everyone (records in chain order), learners
     *                  (userid => records in chain order), any (bool)
     */
    public static function for_course(int $courseid): stdClass {
        global $DB;
        if (!PHPUNIT_TEST && isset(self::$cache[$courseid])) {
            return self::$cache[$courseid];
        }
        $chain = self::get_chain($courseid);
        $order = array_flip(array_keys($chain));
        [$insql, $params] = $DB->get_in_or_equal(array_keys($chain), SQL_PARAMS_NAMED, 'ddc');
        $records = $DB->get_records_select(self::TABLE, "contextid {$insql}", $params);
        usort($records, fn($a, $b) => $order[(int) $a->contextid] <=> $order[(int) $b->contextid]);
        $result = (object) ['chain' => $chain, 'everyone' => [], 'learners' => [], 'any' => (bool) $records];
        foreach ($records as $record) {
            if ((int) $record->userid === 0) {
                $result->everyone[] = $record;
            } else {
                $result->learners[(int) $record->userid][] = $record;
            }
        }
        return self::$cache[$courseid] = $result;
    }

    /**
     * The defaults that answer RA and LLN for a learner in a course.
     *
     * @param stdClass $defaults From {@see for_course()}
     * @param int $userid
     * @return stdClass[] 'ra' and/or 'lln' => value (0 or 1), details, record (the default), text (where it came from)
     */
    public static function resolve(stdClass $defaults, int $userid): array {
        $result = [];
        $candidates = array_merge($defaults->learners[$userid] ?? [], $defaults->everyone);
        foreach (['ra', 'lln'] as $field) {
            foreach ($candidates as $record) {
                if ($record->$field === null) {
                    continue;
                }
                $result[$field] = (object) [
                    'value' => (int) $record->$field,
                    'details' => (int) $record->$field ? trim((string) $record->{$field . 'details'}) : '',
                    'record' => $record,
                    'text' => self::describe($record, $defaults->chain[(int) $record->contextid] ?? null),
                ];
                break;
            }
        }
        return $result;
    }

    /**
     * Where a default came from, in words, e.g. "Course default for everyone, set 3/02/2027, 09:15 by Jane Smith: No
     * adjustments identified at enrolment".
     *
     * @param stdClass $record
     * @param context|null $context The context it's set in (looked up if not given)
     * @param identity|null $identity Redaction for staff names
     * @return string
     */
    public static function describe(stdClass $record, ?context $context = null, ?identity $identity = null): string {
        $context = $context ?? context::instance_by_id((int) $record->contextid, IGNORE_MISSING);
        $setter = $record->usermodified ? \core_user::get_user($record->usermodified) : null;
        $name = $setter ? fullname($setter) : '';
        $a = (object) [
            'level' => self::level_name($context),
            'date' => dates::datetime((int) $record->timemodified),
            'by' => $identity ? $identity->staff($name) : $name,
            'basis' => trim((string) $record->basis),
        ];
        $key = ((int) $record->userid ? 'ddefsourcelearner' : 'ddefsourceeveryone') . ($a->basis === '' ? 'nobasis' : '');
        return get_string($key, 'report_evidencereporter', $a);
    }

    /**
     * "Course default" or "Category default (Name)".
     *
     * @param context|null $context
     * @return string
     */
    public static function level_name(?context $context): string {
        if ($context && $context->contextlevel == CONTEXT_COURSECAT) {
            $category = \core_course_category::get($context->instanceid, IGNORE_MISSING, true);
            return get_string(
                'ddeflevelcategory',
                'report_evidencereporter',
                $category ? $category->get_formatted_name() : ''
            );
        }
        return get_string('ddeflevelcourse', 'report_evidencereporter');
    }

    /**
     * Defaults set in one context.
     *
     * @param int $contextid
     * @return stdClass[] userid (0 for everyone) => record
     */
    public static function get_for_context(int $contextid): array {
        global $DB;
        $result = [];
        foreach ($DB->get_records(self::TABLE, ['contextid' => $contextid], 'id') as $record) {
            $result[(int) $record->userid] = $record;
        }
        return $result;
    }

    /**
     * One default.
     *
     * @param int $contextid
     * @param int $userid 0 for everyone
     * @return stdClass|null
     */
    public static function get(int $contextid, int $userid): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['contextid' => $contextid, 'userid' => $userid]) ?: null;
    }

    /**
     * Check a default before saving.
     *
     * @param array $data ra, lln (null not set, 0 no, 1 yes), radetails, llndetails, basis
     * @return array field => error
     */
    public static function validate(array $data): array {
        $errors = [];
        foreach (['ra', 'lln'] as $field) {
            if (($data[$field] ?? null) === 1 && trim((string) ($data[$field . 'details'] ?? '')) === '') {
                $errors[$field . 'details'] = get_string('decl' . $field . 'detailsrequired', 'report_evidencereporter');
            }
        }
        $any = ($data['ra'] ?? null) !== null || ($data['lln'] ?? null) !== null;
        if ($any && trim((string) ($data['basis'] ?? '')) === '') {
            $errors['basis'] = get_string('ddefbasisrequired', 'report_evidencereporter');
        }
        return $errors;
    }

    /**
     * Save a default (or remove it when neither RA nor LLN is set).
     *
     * @param context $context A course or category context
     * @param int $userid 0 for everyone
     * @param array $data See {@see validate()}; must be valid
     * @return bool Whether anything changed
     */
    public static function save(context $context, int $userid, array $data): bool {
        global $DB, $USER;
        $old = self::get((int) $context->id, $userid);
        $record = (object) [
            'contextid' => (int) $context->id,
            'userid' => $userid,
            'ra' => $data['ra'] ?? null,
            'radetails' => ($data['ra'] ?? null) === 1 ? trim((string) $data['radetails']) : '',
            'lln' => $data['lln'] ?? null,
            'llndetails' => ($data['lln'] ?? null) === 1 ? trim((string) $data['llndetails']) : '',
            'basis' => trim((string) ($data['basis'] ?? '')),
            'usermodified' => (int) $USER->id,
            'timemodified' => time(),
        ];
        self::reset_cache();
        if ($record->ra === null && $record->lln === null) {
            if ($old) {
                self::delete((int) $old->id);
                return true;
            }
            return false;
        }
        if ($old) {
            if (self::same($old, $record)) {
                return false;
            }
            $record->id = (int) $old->id;
            $DB->update_record(self::TABLE, $record);
        } else {
            $record->timecreated = $record->timemodified;
            $record->id = $DB->insert_record(self::TABLE, $record);
        }
        \report_evidencereporter\event\declaration_default_saved::create([
            'objectid' => $record->id,
            'context' => $context,
            'relateduserid' => $userid ?: null,
            'other' => ['ra' => $record->ra, 'lln' => $record->lln],
        ])->trigger();
        return true;
    }

    /**
     * Do two defaults say the same thing?
     *
     * @param stdClass $a
     * @param stdClass $b
     * @return bool
     */
    private static function same(stdClass $a, stdClass $b): bool {
        $value = fn($v) => $v === null ? null : (int) $v;
        foreach (['radetails', 'llndetails', 'basis'] as $field) {
            if (trim((string) $a->$field) !== trim((string) $b->$field)) {
                return false;
            }
        }
        return $value($a->ra) === $value($b->ra) && $value($a->lln) === $value($b->lln);
    }

    /**
     * Remove a default.
     *
     * @param int $id
     */
    public static function delete(int $id): void {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['id' => $id]);
        if (!$record) {
            return;
        }
        $DB->delete_records(self::TABLE, ['id' => $id]);
        self::reset_cache();
        $context = context::instance_by_id((int) $record->contextid, IGNORE_MISSING);
        if ($context) {
            \report_evidencereporter\event\declaration_default_saved::create([
                'objectid' => $id,
                'context' => $context,
                'relateduserid' => (int) $record->userid ?: null,
                'other' => ['ra' => null, 'lln' => null],
            ])->trigger();
        }
    }

    /**
     * Remove every default set in a context (the course or category was deleted).
     *
     * @param int $contextid
     */
    public static function delete_for_context(int $contextid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['contextid' => $contextid]);
        self::reset_cache();
    }

    /**
     * May the current user set defaults here? Only where reasonable adjustments are recorded at all.
     *
     * @param context $context A course or category context
     * @return bool
     */
    public static function can_manage(context $context): bool {
        return reasonable_adjustments::get_enabled_profiles()
            && in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT])
            && has_capability('report/evidencereporter:managedefaults', $context);
    }

    /**
     * The learners a default can be set for here: those enrolled in the course, or in any course in the category (and
     * its subcategories), who are graded on competencies.
     *
     * @param context $context
     * @return stdClass[] userid => user (names)
     */
    public static function get_learners(context $context): array {
        $fields = 'u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename,
                   u.email';
        if ($context->contextlevel == CONTEXT_COURSE) {
            return get_enrolled_users(
                $context,
                'moodle/competency:coursecompetencygradable',
                0,
                $fields,
                'u.lastname, u.firstname'
            );
        }
        $result = [];
        $category = \core_course_category::get($context->instanceid, MUST_EXIST, true);
        $courses = $category->get_courses(['recursive' => true, 'idonly' => true]);
        foreach ($courses as $courseid) {
            $result += get_enrolled_users(
                context_course::instance($courseid),
                'moodle/competency:coursecompetencygradable',
                0,
                $fields,
                'u.lastname, u.firstname'
            );
        }
        uasort($result, fn($a, $b) => strcasecmp($a->lastname . ' ' . $a->firstname, $b->lastname . ' ' . $b->firstname));
        return $result;
    }
}
