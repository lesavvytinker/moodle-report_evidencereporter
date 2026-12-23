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
 * Validation log: a record of one validation. Either after assessment, made from a validation sample (the validators'
 * judgement of each sampled judgement), or a pre-use review of one assessment tool (their answer to each check, beside
 * the tool's facts; see {@see tool_review}). Both record who validated (with credentials and an independence
 * declaration), findings and the actions agreed, then sign-off. Once finalised the record is locked and fingerprinted
 * (SHA-256 of its content), so later changes would show.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation {
    /** @var string Validations. */
    public const TABLE = 'report_evidencereporter_val';
    /** @var string Validators on a validation. */
    public const VALIDATORS = 'report_evidencereporter_valr';
    /** @var string The validators' judgement of each sampled judgement. */
    public const JUDGEMENTS = 'report_evidencereporter_valj';
    /** @var string Findings, with the action agreed for each. */
    public const FINDINGS = 'report_evidencereporter_valf';
    /** @var string A pre-use review's answer to each check. */
    public const CHECKS = 'report_evidencereporter_valc';

    /** @var string Validation of judgements after assessment, from a sample. */
    public const TYPE_POST = 'post';
    /** @var string Pre-use review of an assessment tool. */
    public const TYPE_PRE = 'pre';

    /** @var string Capability to see and run validations. */
    public const CAPABILITY = 'report/evidencereporter:validate';

    /** @var string Draft status. */
    public const DRAFT = 'draft';
    /** @var string Finalised (locked) status. */
    public const FINAL = 'final';


    /** @var string A validator hasn't confirmed the record. */
    public const CONFIRM_NONE = 'none';
    /** @var string A validator confirmed the record as it is now. */
    public const CONFIRM_DONE = 'confirmed';
    /** @var string A validator confirmed the record, and it has changed since. */
    public const CONFIRM_STALE = 'stale';
    /** @var string File area for a validator's confirmation recorded for them (e.g. a signed report). */
    public const CONFIRM_FILEAREA = 'validatorconfirm';
    /** @var string[] Validator judgements of a sampled judgement. */
    public const JUDGEMENT_OPTIONS = ['agree', 'agreenotes', 'disagree'];

    /** @var string[] Kinds of finding. */
    public const FINDING_TYPES = ['strength', 'improvement'];

    /**
     * Start a validation from a sample.
     *
     * @param string $name
     * @param int $sampleid
     * @return int The validation's ID
     */
    public static function create(string $name, int $sampleid): int {
        global $DB, $USER;
        $DB->get_record(sampling::TABLE, ['id' => $sampleid], 'id', MUST_EXIST);
        $now = time();
        return (int) $DB->insert_record(self::TABLE, (object) [
            'name' => $name,
            'type' => 'post',
            'sampleid' => $sampleid,
            'status' => self::DRAFT,
            'summary' => '',
            'createdby' => (int) $USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
            'finalisedby' => 0,
            'timefinalised' => 0,
            'contenthash' => '',
            'cmid' => 0,
            'toolversion' => null,
            'snapshot' => null,
        ]);
    }

    /**
     * Start a pre-use review of an assessment tool, at its current version.
     *
     * @param string $name
     * @param int $cmid
     * @return int The validation's ID
     */
    public static function create_preuse(string $name, int $cmid): int {
        global $DB, $USER;
        $DB->get_record('course_modules', ['id' => $cmid], 'id', MUST_EXIST);
        $now = time();
        return (int) $DB->insert_record(self::TABLE, (object) [
            'name' => $name,
            'type' => self::TYPE_PRE,
            'sampleid' => 0,
            'status' => self::DRAFT,
            'summary' => '',
            'createdby' => (int) $USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
            'finalisedby' => 0,
            'timefinalised' => 0,
            'contenthash' => '',
            'cmid' => $cmid,
            'toolversion' => tool_details::get($cmid)->toolversion,
            'snapshot' => null,
        ]);
    }

    /**
     * Whether a validation is a pre-use review of a tool.
     *
     * @param stdClass $validation
     * @return bool
     */
    public static function is_preuse(stdClass $validation): bool {
        return $validation->type === self::TYPE_PRE;
    }

    /**
     * The tool a pre-use review is of, if it still exists.
     *
     * @param stdClass $validation
     * @return \cm_info|null
     */
    public static function get_tool(stdClass $validation): ?\cm_info {
        global $DB;
        if (!self::is_preuse($validation) || !$validation->cmid) {
            return null;
        }
        $courseid = $DB->get_field('course_modules', 'course', ['id' => $validation->cmid]);
        if (!$courseid) {
            return null;
        }
        $cms = get_fast_modinfo((int) $courseid)->get_cms();
        return $cms[(int) $validation->cmid] ?? null;
    }

    /**
     * Whether the tool has a different version now from the one a finalised pre-use review covered.
     *
     * @param stdClass $validation
     * @param int|null $cmid The tool to compare (default the one reviewed; a restored copy when the review carried over)
     * @return bool
     */
    public static function is_stale(stdClass $validation, ?int $cmid = null): bool {
        if (!self::is_preuse($validation) || !self::is_final($validation)) {
            return false;
        }
        $version = trim((string) tool_details::get($cmid ?? (int) $validation->cmid)->toolversion);
        return $version !== trim((string) $validation->toolversion);
    }

    /**
     * Parts of a finalised pre-use review's tool that changed since it was finalised (instructions, grade, rubric or
     * marking guide, competencies). Reviews finalised before fingerprints were kept have none.
     *
     * @param stdClass $validation
     * @param cm_info|null $cm The tool to compare (default the one reviewed; a restored copy when the review carried over)
     * @return string[] See {@see tool_fingerprint::PARTS}
     */
    public static function changed_parts(stdClass $validation, ?cm_info $cm = null): array {
        if (!self::is_preuse($validation) || !self::is_final($validation) || empty($validation->toolhashes)) {
            return [];
        }
        $cm = $cm ?? self::get_tool($validation);
        return $cm ? tool_fingerprint::changed($cm, json_decode((string) $validation->toolhashes, true) ?: []) : [];
    }

    /**
     * The latest finalised pre-use review of a tool: its own, or, for a copy restored at rollover (or duplicated) with
     * none of its own, the review it carries from the activity it was copied from. A carried review has carriedfor set to
     * the copy's cmid (its cmid is still the activity reviewed).
     *
     * @param int $cmid
     * @return stdClass|null
     */
    public static function latest_preuse(int $cmid): ?stdClass {
        global $DB;
        $records = $DB->get_records(
            self::TABLE,
            ['type' => self::TYPE_PRE, 'cmid' => $cmid, 'status' => self::FINAL],
            'timefinalised DESC, id DESC',
            '*',
            0,
            1
        );
        if ($records) {
            return reset($records);
        }
        $origin = rollover::origin($cmid);
        if (!$origin || (int) $origin->origincmid === $cmid) {
            return null;
        }
        $records = $DB->get_records(
            self::TABLE,
            ['type' => self::TYPE_PRE, 'cmid' => (int) $origin->origincmid, 'status' => self::FINAL],
            'timefinalised DESC, id DESC',
            '*',
            0,
            1
        );
        if (!$records) {
            return null;
        }
        $review = reset($records);
        $review->carriedfor = $cmid;
        return $review;
    }

    /**
     * A tool's pre-use review status, for evidence summaries and packs: the latest finalised review, and whether the
     * tool has a different version now.
     *
     * @param int $cmid
     * @param identity|null $identity To redact reviewers' names as staff names
     * @return stdClass status (reviewed, stale or none), version (now), reviewedversion, date, reviewers, line (text)
     */
    public static function tool_status(int $cmid, ?identity $identity = null): stdClass {
        global $DB;
        $now = trim((string) tool_details::get($cmid)->toolversion);
        $review = self::latest_preuse($cmid);
        $result = (object) ['status' => 'none', 'version' => $now, 'reviewedversion' => '', 'date' => '',
            'reviewers' => '', 'line' => get_string('toolstatus_none', 'report_evidencereporter')];
        if (!$review) {
            return $result;
        }
        $names = array_map(
            fn($v) => $identity ? $identity->staff((string) $v->name) : (string) $v->name,
            self::get_validators((int) $review->id)
        );
        $result->reviewedversion = trim((string) $review->toolversion);
        $result->date = dates::date((int) $review->timefinalised);
        $result->reviewers = implode(', ', array_unique($names));
        $carried = !empty($review->carriedfor);
        $cm = null;
        if ($carried) {
            $course = $DB->get_field('course_modules', 'course', ['id' => $cmid]);
            try {
                $cm = $course ? get_fast_modinfo((int) $course)->get_cm($cmid) : null;
            } catch (\moodle_exception $e) {
                $cm = null;
            }
        }
        $result->carried = $carried;
        $result->status = self::is_stale($review, $cmid) ? 'stale' : 'reviewed';
        $result->changed = $result->status === 'reviewed' && (!$carried || $cm) ? self::changed_parts($review, $cm) : [];
        $a = (object) ['date' => $result->date, 'reviewers' => $result->reviewers,
            'version' => $result->reviewedversion !== '' ? $result->reviewedversion : '-', 'now' => $now !== '' ? $now : '-',
            'parts' => tool_fingerprint::describe($result->changed)];
        if ($result->changed) {
            // Changed since the review without a new version: not a current review.
            $result->status = 'stale';
            $result->line = get_string('toolstatus_changed', 'report_evidencereporter', $a);
        } else {
            $result->line = get_string('toolstatus_' . $result->status, 'report_evidencereporter', $a);
        }
        if ($carried) {
            $result->line .= ' ' . get_string('toolstatus_carried', 'report_evidencereporter', rollover::source_name($cmid));
        }
        return $result;
    }

    /**
     * Record the reviewers' answer to a check of the tool.
     *
     * @param int $validationid
     * @param string $check One of {@see tool_review::CHECKS}
     * @param string $response One of {@see tool_review::RESPONSES}, or '' to clear it
     * @param string $notes
     */
    public static function set_check(int $validationid, string $check, string $response, string $notes): void {
        global $DB, $USER;
        self::require_draft($validationid);
        if (!array_key_exists($check, tool_review::CHECKS)) {
            throw new \coding_exception('Unknown check ' . $check);
        }
        if ($response !== '' && !in_array($response, tool_review::RESPONSES, true)) {
            throw new \coding_exception('Unknown response ' . $response);
        }
        $existing = $DB->get_record(self::CHECKS, ['validationid' => $validationid, 'checkname' => $check]);
        if ($response === '' && trim($notes) === '') {
            if ($existing) {
                $DB->delete_records(self::CHECKS, ['id' => $existing->id]);
                self::touch($validationid);
            }
            return;
        }
        if ($existing && $existing->response === $response && (string) $existing->notes === $notes) {
            return;
        }
        $record = (object) ['validationid' => $validationid, 'checkname' => $check, 'response' => $response,
            'notes' => $notes, 'userid' => (int) $USER->id, 'timemodified' => time()];
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record(self::CHECKS, $record);
        } else {
            $DB->insert_record(self::CHECKS, $record);
        }
        self::touch($validationid);
    }

    /**
     * A pre-use review's answers, by check.
     *
     * @param int $validationid
     * @return stdClass[] check => record
     */
    public static function get_checks(int $validationid): array {
        global $DB;
        $bycheck = [];
        foreach ($DB->get_records(self::CHECKS, ['validationid' => $validationid]) as $record) {
            $bycheck[$record->checkname] = $record;
        }
        return $bycheck;
    }

    /**
     * The tool facts a pre-use review shows: as kept when it was finalised, or the tool's facts now.
     *
     * @param stdClass $validation
     * @return array See {@see tool_review::facts()}
     */
    public static function get_facts(stdClass $validation): array {
        if (self::is_final($validation) && $validation->snapshot) {
            return json_decode($validation->snapshot, true) ?: [];
        }
        $cm = self::get_tool($validation);
        return $cm ? tool_review::facts($cm) : [];
    }

    /**
     * A validation.
     *
     * @param int $id
     * @return stdClass
     */
    public static function get(int $id): stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * All validations, newest first, with their sample's name.
     *
     * @return stdClass[]
     */
    public static function get_all(): array {
        global $DB;
        return array_values($DB->get_records_sql(
            "SELECT v.*, s.name AS samplename
               FROM {" . self::TABLE . "} v
          LEFT JOIN {" . sampling::TABLE . "} s ON s.id = v.sampleid
           ORDER BY v.timecreated DESC, v.id DESC"
        ));
    }

    /**
     * Whether a validation is finalised (and so can't be changed).
     *
     * @param stdClass|int $validation
     * @return bool
     */
    public static function is_final($validation): bool {
        $validation = is_object($validation) ? $validation : self::get((int) $validation);
        return $validation->status === self::FINAL;
    }

    /**
     * Throw if a validation is finalised.
     *
     * @param int $validationid
     */
    public static function require_draft(int $validationid): void {
        if (self::is_final($validationid)) {
            throw new \moodle_exception('validationlocked', 'report_evidencereporter');
        }
    }

    /**
     * Mark a validation as changed.
     *
     * @param int $validationid
     */
    public static function touch(int $validationid): void {
        global $DB;
        $DB->set_field(self::TABLE, 'timemodified', time(), ['id' => $validationid]);
    }

    /**
     * Save the overall summary.
     *
     * @param int $validationid
     * @param string $summary
     */
    public static function set_summary(int $validationid, string $summary): void {
        global $DB;
        self::require_draft($validationid);
        $DB->set_field(self::TABLE, 'summary', $summary, ['id' => $validationid]);
        self::touch($validationid);
    }

    /**
     * Add a validator: a Moodle user (credentials read from their profile when not given) or someone from outside,
     * by name and organisation.
     *
     * @param int $validationid
     * @param stdClass $data userid (0 for external), name, organisation, credentials, designed, delivered, independent,
     *     declared
     * @return int
     */
    public static function add_validator(int $validationid, stdClass $data): int {
        global $DB;
        self::require_draft($validationid);
        $userid = (int) ($data->userid ?? 0);
        $name = trim((string) ($data->name ?? ''));
        $credentials = trim((string) ($data->credentials ?? ''));
        if ($userid) {
            $user = \core_user::get_user($userid, '*', MUST_EXIST);
            $name = fullname($user);
            if ($credentials === '') {
                $credentials = credentials::plain($userid, time());
            }
        }
        if ($name === '') {
            throw new \coding_exception('A validator needs a user or a name');
        }
        // Someone on this site makes their own declaration, in My validations: nobody can tick it for them.
        $declared = !$userid && !empty($data->declared);
        $id = (int) $DB->insert_record(self::VALIDATORS, (object) [
            'validationid' => $validationid,
            'userid' => $userid,
            'name' => $name,
            'organisation' => trim((string) ($data->organisation ?? '')),
            'credentials' => $credentials,
            'designed' => empty($data->designed) ? 0 : 1,
            'delivered' => empty($data->delivered) ? 0 : 1,
            'independent' => empty($data->independent) ? 0 : 1,
            'declared' => $declared ? 1 : 0,
            'timedeclared' => $declared ? time() : 0,
            'timecreated' => time(),
        ]);
        self::touch($validationid);
        if ($userid) {
            notifications::validator_added($validationid, $userid);
        }
        return $id;
    }

    /**
     * A validator's own independence declaration: any part they had in designing, delivering or assessing the training,
     * and that they'll judge it fairly. Only the validator can make it, and they can change it until the record is
     * finalised. What they declare replaces what was entered when they were added.
     *
     * @param int $validatorid
     * @param stdClass $data designed, delivered, independent
     */
    public static function declare_independence(int $validatorid, stdClass $data): void {
        global $DB;
        $validator = $DB->get_record(self::VALIDATORS, ['id' => $validatorid], '*', MUST_EXIST);
        $validationid = (int) $validator->validationid;
        self::require_draft($validationid);
        if (!self::is_self($validator)) {
            throw new \moodle_exception('validatordeclareself', 'report_evidencereporter');
        }
        $DB->update_record(self::VALIDATORS, (object) [
            'id' => $validatorid,
            'designed' => empty($data->designed) ? 0 : 1,
            'delivered' => empty($data->delivered) ? 0 : 1,
            'independent' => empty($data->independent) ? 0 : 1,
            'declared' => 1,
            'timedeclared' => time(),
        ]);
        self::touch($validationid);
        notifications::validator_confirmed($validationid);
    }

    /**
     * Remove a validator (draft only).
     *
     * @param int $validationid
     * @param int $validatorid
     */
    public static function remove_validator(int $validationid, int $validatorid): void {
        global $DB;
        self::require_draft($validationid);
        if ($DB->record_exists(self::VALIDATORS, ['id' => $validatorid, 'validationid' => $validationid])) {
            get_file_storage()->delete_area_files(
                \context_system::instance()->id,
                'report_evidencereporter',
                self::CONFIRM_FILEAREA,
                $validatorid
            );
        }
        $DB->delete_records(self::VALIDATORS, ['id' => $validatorid, 'validationid' => $validationid]);
        self::touch($validationid);
    }

    /**
     * A validation's validators.
     *
     * @param int $validationid
     * @return stdClass[]
     */
    public static function get_validators(int $validationid): array {
        global $DB;
        return array_values($DB->get_records(self::VALIDATORS, ['validationid' => $validationid], 'id'));
    }

    /**
     * The sample's judgements that are still in it (not swapped out), in order.
     *
     * @param stdClass $validation
     * @return stdClass[]
     */
    public static function get_items(stdClass $validation): array {
        if (self::is_preuse($validation)) {
            return [];
        }
        return sampling::get_items((int) $validation->sampleid, false);
    }

    /**
     * Each sampled judgement as a validator sees it: whose, for which unit and course, who made it, a link to the
     * evidence, and who has judged it so far.
     *
     * @param stdClass $validation
     * @return array sample item ID => ['title' => text, 'details' => HTML]
     */
    public static function item_labels(stdClass $validation): array {
        global $DB;
        $person = function (int $userid): string {
            $user = $userid ? \core_user::get_user($userid) : null;
            return $user ? fullname($user) : '-';
        };
        $judgements = self::get_judgements((int) $validation->id);
        $units = [];
        $labels = [];
        foreach (self::get_items($validation) as $n => $item) {
            $learner = \core_user::get_user($item->userid);
            $units[$item->competencyid] ??= $DB->get_record(
                'competency',
                ['id' => $item->competencyid],
                'id, shortname, idnumber'
            );
            $unit = $units[$item->competencyid] ? scope::unit_label($units[$item->competencyid]) : '';
            $summary = new \moodle_url('/report/evidencereporter/print.php', ['userid' => $item->userid,
                'scope' => scope::UNIT, 'competencyid' => $item->competencyid, 'courseid' => $item->courseid]);
            $j = $judgements[(int) $item->id] ?? null;
            $details = implode(' · ', array_filter([
                terms::get('assessor') . ': ' . s($person((int) $item->assessorid)),
                terms::str('sampleresult') . ': ' . s($item->result),
                $item->judged ? terms::str('samplejudged') . ': ' . dates::date((int) $item->judged) : '',
                \html_writer::link($summary, terms::str('validationopenevidence'), ['target' => '_blank']),
            ]));
            if ($j && (int) $j->userid) {
                $details .= \html_writer::div(s(get_string('validationjudgedby', 'report_evidencereporter', [
                    'name' => $person((int) $j->userid),
                    'when' => dates::datetime((int) $j->timemodified),
                ])), 'small text-muted');
            }
            $labels[(int) $item->id] = [
                'title' => '#' . ($n + 1) . ' ' . ($learner ? fullname($learner) : '') . ' — ' . $unit . ' — '
                    . format_string((string) $DB->get_field('course', 'shortname', ['id' => $item->courseid])),
                'details' => $details,
            ];
        }
        return $labels;
    }

    /**
     * Record the validators' judgement of a sampled judgement.
     *
     * @param int $validationid
     * @param int $sitemid
     * @param string $judgement One of JUDGEMENT_OPTIONS, or '' to clear it
     * @param string $comment
     */
    public static function set_judgement(int $validationid, int $sitemid, string $judgement, string $comment): void {
        global $DB, $USER;
        self::require_draft($validationid);
        if ($judgement !== '' && !in_array($judgement, self::JUDGEMENT_OPTIONS, true)) {
            throw new \coding_exception('Unknown judgement ' . $judgement);
        }
        $existing = $DB->get_record(self::JUDGEMENTS, ['validationid' => $validationid, 'sitemid' => $sitemid]);
        if ($judgement === '' && trim($comment) === '') {
            if ($existing) {
                $DB->delete_records(self::JUDGEMENTS, ['id' => $existing->id]);
                self::touch($validationid);
            }
            return;
        }
        if ($existing && $existing->judgement === $judgement && $existing->notes === $comment) {
            return;
        }
        $record = (object) [
            'validationid' => $validationid,
            'sitemid' => $sitemid,
            'judgement' => $judgement,
            'notes' => $comment,
            'userid' => (int) $USER->id,
            'timemodified' => time(),
        ];
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record(self::JUDGEMENTS, $record);
        } else {
            $DB->insert_record(self::JUDGEMENTS, $record);
        }
        self::touch($validationid);
    }

    /**
     * Judgements recorded on a validation, by sample item ID.
     *
     * @param int $validationid
     * @return stdClass[]
     */
    public static function get_judgements(int $validationid): array {
        global $DB;
        $byitem = [];
        foreach ($DB->get_records(self::JUDGEMENTS, ['validationid' => $validationid]) as $record) {
            $byitem[(int) $record->sitemid] = $record;
        }
        return $byitem;
    }

    /**
     * Add a finding, with the action agreed (for an improvement).
     *
     * @param int $validationid
     * @param stdClass $data type, finding, action, ownerid, duedate
     * @return int
     */
    public static function add_finding(int $validationid, stdClass $data): int {
        global $DB, $USER;
        self::require_draft($validationid);
        $type = in_array($data->type ?? '', self::FINDING_TYPES, true) ? $data->type : 'improvement';
        $now = time();
        $id = (int) $DB->insert_record(self::FINDINGS, (object) [
            'validationid' => $validationid,
            'type' => $type,
            'finding' => trim((string) $data->finding),
            'action' => trim((string) ($data->action ?? '')),
            'ownerid' => (int) ($data->ownerid ?? 0),
            'duedate' => (int) ($data->duedate ?? 0),
            'status' => 'open',
            'closednote' => '',
            'timeclosed' => 0,
            'closedby' => 0,
            'createdby' => (int) ($data->createdby ?? $USER->id),
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        self::touch($validationid);
        return $id;
    }

    /**
     * Change a finding (draft only): for example to give a validator's suggested action an owner and a due date.
     *
     * @param int $validationid
     * @param int $findingid
     * @param stdClass $data type, finding, action, ownerid, duedate
     */
    public static function update_finding(int $validationid, int $findingid, stdClass $data): void {
        global $DB;
        self::require_draft($validationid);
        $DB->get_record(self::FINDINGS, ['id' => $findingid, 'validationid' => $validationid], 'id', MUST_EXIST);
        $type = in_array($data->type ?? '', self::FINDING_TYPES, true) ? $data->type : 'improvement';
        $improvement = $type === 'improvement';
        $DB->update_record(self::FINDINGS, (object) [
            'id' => $findingid,
            'type' => $type,
            'finding' => trim((string) $data->finding),
            'action' => $improvement ? trim((string) ($data->action ?? '')) : '',
            'ownerid' => $improvement ? (int) ($data->ownerid ?? 0) : 0,
            'duedate' => $improvement ? (int) ($data->duedate ?? 0) : 0,
            'timemodified' => time(),
        ]);
        self::touch($validationid);
    }

    /**
     * Whether a user is a validator on a draft, and so may answer a pre-use review's checks or judge a sample's
     * judgements, and suggest findings.
     *
     * @param stdClass $validation
     * @param int $userid
     * @return bool
     */
    public static function can_answer(stdClass $validation, int $userid): bool {
        global $DB;
        return $userid && !self::is_final($validation)
            && $DB->record_exists(self::VALIDATORS, ['validationid' => $validation->id, 'userid' => $userid]);
    }

    /**
     * Remove a finding (draft only).
     *
     * @param int $validationid
     * @param int $findingid
     */
    public static function remove_finding(int $validationid, int $findingid): void {
        global $DB;
        self::require_draft($validationid);
        $DB->delete_records(self::FINDINGS, ['id' => $findingid, 'validationid' => $validationid]);
        self::touch($validationid);
    }

    /**
     * Close an action, with a note on what was done. Allowed after finalising: actions are carried out after the
     * validation is signed off, and closing one doesn't change the signed-off record.
     *
     * @param int $findingid
     * @param string $note
     */
    public static function close_action(int $findingid, string $note): void {
        global $DB, $USER;
        $DB->update_record(self::FINDINGS, (object) [
            'id' => $findingid,
            'status' => 'closed',
            'closednote' => trim($note),
            'closedby' => (int) $USER->id,
            'timeclosed' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Findings on a validation.
     *
     * @param int $validationid
     * @return stdClass[]
     */
    public static function get_findings(int $validationid): array {
        global $DB;
        return array_values($DB->get_records(self::FINDINGS, ['validationid' => $validationid], 'type DESC, id'));
    }

    /**
     * What ties someone on this site to what's being validated: sampled judgements they made, or gave one of several
     * marks for, and a course they can edit (so they may have designed its assessment).
     *
     * @param stdClass $validation
     * @param int $userid
     * @return stdClass assessed (int, how many sampled judgements), course (string, a course they can edit, or '')
     */
    public static function involvement(stdClass $validation, int $userid): stdClass {
        $result = (object) ['assessed' => 0, 'course' => ''];
        if (!$userid) {
            return $result;
        }
        $courseids = [];
        foreach (self::get_items($validation) as $item) {
            $courseids[(int) $item->courseid] = true;
            if (
                (int) $item->assessorid === $userid || multiple_markers::marked_unit(
                    $userid,
                    (int) $item->userid,
                    (int) $item->courseid,
                    (int) $item->competencyid
                )
            ) {
                $result->assessed++;
            }
        }
        if (self::is_preuse($validation) && ($cm = self::get_tool($validation))) {
            $courseids[(int) $cm->course] = true;
        }
        foreach (array_keys($courseids) as $courseid) {
            $context = \context_course::instance($courseid, IGNORE_MISSING);
            if ($context && has_capability('moodle/course:manageactivities', $context, $userid)) {
                $result->course = format_string(get_course($courseid)->shortname);
                break;
            }
        }
        return $result;
    }

    /**
     * An involvement in words.
     *
     * @param stdClass $involvement From {@see involvement()}
     * @param string $name
     * @return string[]
     */
    public static function involvement_text(stdClass $involvement, string $name): array {
        $lines = [];
        if ($involvement->assessed) {
            $lines[] = get_string(
                'validationwarnassessed',
                'report_evidencereporter',
                ['name' => $name, 'count' => $involvement->assessed]
            );
        }
        if ($involvement->course !== '') {
            $lines[] = get_string(
                'validationwarneditor',
                'report_evidencereporter',
                ['name' => $name, 'course' => $involvement->course]
            );
        }
        return $lines;
    }

    /**
     * Independence warnings: a validator assessed a sampled judgement, or (as a Moodle user) can edit a course the
     * sample was drawn from, or declared they designed or delivered the training.
     *
     * @param stdClass $validation
     * @return string[] Warnings, as text
     */
    public static function independence_warnings(stdClass $validation): array {
        $warnings = [];
        $validators = self::get_validators((int) $validation->id);
        $notinvolved = 0;
        foreach ($validators as $validator) {
            $lines = self::involvement_text(self::involvement($validation, (int) $validator->userid), $validator->name);
            if ($validator->designed || $validator->delivered) {
                $lines[] = terms::str('validationwarndeclared', $validator->name);
            }
            $warnings = array_merge($warnings, $lines);
            $notinvolved += $lines ? 0 : 1;
        }
        // The flag for vocational training says this more strongly.
        if ($validators && !$notinvolved && !self::not_independent($validation)) {
            $warnings[] = terms::str('validationwarnnoindependent');
        }
        return $warnings;
    }

    /**
     * Whether a validation after assessment was decided only by people who designed, delivered or assessed the training,
     * which Outcome Standard 1.5 doesn't allow. Australian vocational training only, and only on what's known: what they
     * declared, or sampled judgements they made. Being able to edit a course isn't enough. It's a flag: nothing is
     * blocked, and it's for staff, never learners.
     *
     * @param stdClass $validation
     * @return bool
     */
    public static function not_independent(stdClass $validation): bool {
        if (self::is_preuse($validation) || !self::is_au_vet($validation)) {
            return false;
        }
        $validators = self::get_validators((int) $validation->id);
        foreach ($validators as $validator) {
            if (
                !$validator->designed && !$validator->delivered
                    && !self::involvement($validation, (int) $validator->userid)->assessed
            ) {
                return false;
            }
        }
        return (bool) $validators;
    }

    /**
     * Whether any unit in a validation's sample uses the Australian VET profile.
     *
     * @param stdClass $validation
     * @return bool
     */
    private static function is_au_vet(stdClass $validation): bool {
        global $DB;
        $unitids = array_unique(array_map(fn($item) => (int) $item->competencyid, self::get_items($validation)));
        $frameworkids = [];
        if ($unitids) {
            [$insql, $params] = $DB->get_in_or_equal($unitids);
            $frameworkids = $DB->get_fieldset_select('competency', 'DISTINCT competencyframeworkid', "id {$insql}", $params);
        }
        $profiles = terms::get_framework_profiles();
        foreach ($frameworkids as $id) {
            if (($profiles[(int) $id] ?? terms::get_site_profile()) === terms::AU_VET) {
                return true;
            }
        }
        return !$frameworkids && terms::get_site_profile() === terms::AU_VET;
    }

    /**
     * What's still needed before the validation can be finalised.
     *
     * @param stdClass $validation
     * @return string[]
     */
    public static function missing(stdClass $validation): array {
        $missing = [];
        $validators = self::get_validators((int) $validation->id);
        if (!$validators) {
            $missing[] = terms::str('validationmissingvalidator');
        }
        $reviewed = self::reviewed_hash($validation);
        foreach ($validators as $validator) {
            if (!$validator->declared) {
                $missing[] = get_string('validationmissingdeclaration', 'report_evidencereporter', $validator->name);
            }
            $state = self::confirmation_state($validator, $reviewed);
            if ($state === self::CONFIRM_NONE) {
                $missing[] = get_string('validationmissingconfirmation', 'report_evidencereporter', $validator->name);
            } else if ($state === self::CONFIRM_STALE) {
                $missing[] = get_string('validationstaleconfirmation', 'report_evidencereporter', $validator->name);
            }
        }
        $missing = array_merge($missing, self::unanswered($validation));
        foreach (self::get_findings((int) $validation->id) as $finding) {
            if ($finding->type === 'improvement' && ($finding->action === '' || !$finding->ownerid)) {
                $missing[] = get_string('validationmissingaction', 'report_evidencereporter');
                break;
            }
        }
        return $missing;
    }

    /**
     * What the validators still have to answer before anyone can confirm the record: checks without an answer, sampled
     * judgements without theirs, and reasons for a No or a Disagree.
     *
     * @param stdClass $validation
     * @return string[]
     */
    public static function unanswered(stdClass $validation): array {
        $missing = [];
        if (self::is_preuse($validation)) {
            $checks = self::get_checks((int) $validation->id);
            $unanswered = count(array_filter(
                array_keys(tool_review::CHECKS),
                fn($check) => empty($checks[$check]) || $checks[$check]->response === ''
            ));
            if ($unanswered) {
                $missing[] = get_string('preusemissingchecks', 'report_evidencereporter', $unanswered);
            }
            foreach ($checks as $check) {
                if ($check->response === 'no' && trim((string) $check->notes) === '') {
                    $missing[] = get_string('preusemissingnonotes', 'report_evidencereporter');
                    break;
                }
            }
            if (!self::get_tool($validation)) {
                $missing[] = get_string('preusemissingtool', 'report_evidencereporter');
            }
        }
        $judgements = self::get_judgements((int) $validation->id);
        $unjudged = 0;
        foreach (self::get_items($validation) as $item) {
            if (empty($judgements[(int) $item->id]) || $judgements[(int) $item->id]->judgement === '') {
                $unjudged++;
            }
        }
        if ($unjudged) {
            $missing[] = get_string('validationmissingjudgements', 'report_evidencereporter', $unjudged);
        }
        foreach ($judgements as $judgement) {
            if ($judgement->judgement === 'disagree' && trim((string) $judgement->notes) === '') {
                $missing[] = terms::str('validationmissingdisagreecomment');
                break;
            }
        }
        return $missing;
    }

    /**
     * The validation's content as plain data, in a fixed order: what's fingerprinted when it's finalised.
     *
     * @param stdClass $validation
     * @return array
     */
    public static function content(stdClass $validation): array {
        $judgements = self::get_judgements((int) $validation->id);
        $items = [];
        foreach (self::get_items($validation) as $item) {
            $j = $judgements[(int) $item->id] ?? null;
            $items[] = [
                'sitemid' => (int) $item->id,
                'userid' => (int) $item->userid,
                'competencyid' => (int) $item->competencyid,
                'courseid' => (int) $item->courseid,
                'assessorid' => (int) $item->assessorid,
                'result' => (string) $item->result,
                'judgement' => $j ? (string) $j->judgement : '',
                'comment' => $j ? (string) $j->notes : '',
            ];
        }
        $validators = array_map(fn($v) => [
            'userid' => (int) $v->userid,
            'name' => (string) $v->name,
            'organisation' => (string) $v->organisation,
            'credentials' => (string) $v->credentials,
            'designed' => (int) $v->designed,
            'delivered' => (int) $v->delivered,
            'independent' => (int) $v->independent,
            'declared' => (int) $v->declared,
            'timedeclared' => (int) $v->timedeclared,
            'confirmed' => (int) $v->confirmed,
            'timeconfirmed' => (int) $v->timeconfirmed,
            'confirmedby' => (int) $v->confirmedby,
            'confirmhash' => (string) $v->confirmhash,
            'confirmnote' => (string) $v->confirmnote,
        ], self::get_validators((int) $validation->id));
        $findings = array_map(fn($f) => [
            'type' => (string) $f->type,
            'finding' => (string) $f->finding,
            'action' => (string) $f->action,
            'ownerid' => (int) $f->ownerid,
            'duedate' => (int) $f->duedate,
        ], self::get_findings((int) $validation->id));
        $content = [
            'id' => (int) $validation->id,
            'name' => (string) $validation->name,
            'type' => (string) $validation->type,
            'sampleid' => (int) $validation->sampleid,
            'summary' => (string) $validation->summary,
            'validators' => $validators,
            'items' => $items,
            'findings' => $findings,
        ];
        if (self::is_preuse($validation)) {
            $checks = self::get_checks((int) $validation->id);
            $content['cmid'] = (int) $validation->cmid;
            $content['toolversion'] = (string) $validation->toolversion;
            $content['checks'] = [];
            foreach (array_keys(tool_review::CHECKS) as $check) {
                $content['checks'][] = ['check' => $check, 'response' => (string) ($checks[$check]->response ?? ''),
                    'notes' => (string) ($checks[$check]->notes ?? '')];
            }
            $content['snapshot'] = (string) $validation->snapshot;
        }
        // Supporting documents (left out when there are none, so records finalised before they existed still match).
        if ($documents = validation_documents::content((int) $validation->id)) {
            $content['documents'] = $documents;
        }
        return $content;
    }

    /**
     * Fingerprint of a validation's content.
     *
     * @param stdClass $validation
     * @return string SHA-256, hex
     */
    public static function fingerprint(stdClass $validation): string {
        return hash('sha256', json_encode(self::content($validation), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Finalise (sign off and lock) a validation.
     *
     * @param int $validationid
     * @return string[] What's missing (nothing finalised), or [] when finalised
     */
    public static function finalise(int $validationid): array {
        global $DB, $USER;
        $validation = self::get($validationid);
        if (self::is_final($validation)) {
            return [];
        }
        if ($missing = self::missing($validation)) {
            return $missing;
        }
        if (self::is_preuse($validation)) {
            // Keep the facts the reviewers saw, and the version they reviewed.
            $validation->snapshot = json_encode(
                tool_review::facts(self::get_tool($validation)),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            $validation->toolversion = tool_details::get((int) $validation->cmid)->toolversion;
            $tool = self::get_tool($validation);
            $hashes = $tool ? json_encode(tool_fingerprint::parts($tool)) : null;
            $DB->update_record(self::TABLE, (object) ['id' => $validationid, 'snapshot' => $validation->snapshot,
                'toolversion' => $validation->toolversion, 'toolhashes' => $hashes]);
        }
        $DB->update_record(self::TABLE, (object) [
            'id' => $validationid,
            'status' => self::FINAL,
            'finalisedby' => (int) $USER->id,
            'timefinalised' => time(),
            'timemodified' => time(),
            'contenthash' => self::fingerprint($validation),
        ]);
        notifications::validation_finalised(self::get($validationid));
        return [];
    }

    /**
     * Whether a finalised validation's content still matches its fingerprint.
     *
     * @param stdClass $validation
     * @return bool|null Null when not finalised
     */
    public static function verify(stdClass $validation): ?bool {
        if (!self::is_final($validation)) {
            return null;
        }
        return hash_equals((string) $validation->contenthash, self::fingerprint($validation));
    }

    /**
     * Fingerprint of what the validators confirm: the record's content without the validators themselves, so one
     * validator's declaration or confirmation doesn't undo another's, and without actions' owners and due dates.
     *
     * @param stdClass $validation
     * @param bool $legacy As worked out before 0.69.0 (owners and due dates included)
     * @return string SHA-256, hex
     */
    public static function reviewed_hash(stdClass $validation, bool $legacy = false): string {
        $content = self::content($validation);
        unset($content['validators'], $content['snapshot']);
        if (!$legacy) {
            // Who's responsible for an action, and when it's due, is for whoever records the validation to decide: giving
            // a validator's suggested action an owner doesn't need them to confirm again.
            foreach ($content['findings'] as &$finding) {
                unset($finding['ownerid'], $finding['duedate']);
            }
            unset($finding);
        }
        return hash('sha256', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Whether a validator has confirmed the record as it is now.
     *
     * @param stdClass $validator Validator record
     * @param string|null $reviewed {@see reviewed_hash()} of the validation, worked out when not given
     * @return string One of the CONFIRM_ constants
     */
    public static function confirmation_state(stdClass $validator, ?string $reviewed = null): string {
        if (empty($validator->confirmed)) {
            return self::CONFIRM_NONE;
        }
        $reviewed = $reviewed ?? self::reviewed_hash(self::get((int) $validator->validationid));
        if (hash_equals((string) $validator->confirmhash, $reviewed)) {
            return self::CONFIRM_DONE;
        }
        // Confirmed before 0.69.0, when owners and due dates were part of what was confirmed.
        $legacy = self::reviewed_hash(self::get((int) $validator->validationid), true);
        return hash_equals((string) $validator->confirmhash, $legacy) ? self::CONFIRM_DONE : self::CONFIRM_STALE;
    }

    /**
     * A validator's confirmation in words: when they confirmed, or who recorded it for them and how, or that it's
     * still to come or needs doing again.
     *
     * @param stdClass $validator
     * @param string $reviewed {@see reviewed_hash()} of the validation as it is now
     * @return string
     */
    public static function confirmation_text(stdClass $validator, string $reviewed): string {
        $state = self::confirmation_state($validator, $reviewed);
        if ($state === self::CONFIRM_NONE) {
            return get_string('validatornotconfirmed', 'report_evidencereporter');
        }
        $when = dates::datetime((int) $validator->timeconfirmed);
        if ((int) $validator->confirmedby && (int) $validator->confirmedby !== (int) $validator->userid) {
            $by = \core_user::get_user((int) $validator->confirmedby);
            $text = get_string('validatorconfirmedfor', 'report_evidencereporter', [
                'by' => $by ? fullname($by) : '-', 'when' => $when, 'note' => (string) $validator->confirmnote]);
        } else {
            $text = get_string('validatorconfirmedon', 'report_evidencereporter', $when);
        }
        if ($state === self::CONFIRM_STALE) {
            $text .= ' ' . get_string('validatorconfirmstale', 'report_evidencereporter');
        }
        return $text;
    }

    /**
     * Whether the current user may confirm for a validator: the validator themselves, or (with a note saying how they
     * confirmed) someone who records validations.
     *
     * @param stdClass $validator
     * @return bool True when it is the validator themselves
     */
    public static function is_self(stdClass $validator): bool {
        global $USER;
        return !empty($validator->userid) && (int) $validator->userid === (int) $USER->id;
    }

    /**
     * Confirm the record of a validation: by the validator themselves, or recorded for them by someone who records
     * validations, with a note saying how they confirmed (and any file, such as a signed report). There has to be
     * something to confirm: every check answered, or every sampled judgement judged.
     *
     * @param int $validatorid
     * @param string $note Required when recording for someone else
     * @param int $draftitemid Draft file area with the files to keep, when recording for someone else
     */
    public static function confirm(int $validatorid, string $note = '', int $draftitemid = 0): void {
        global $DB, $USER;
        $validator = $DB->get_record(self::VALIDATORS, ['id' => $validatorid], '*', MUST_EXIST);
        $validationid = (int) $validator->validationid;
        self::require_draft($validationid);
        $self = self::is_self($validator);
        $note = trim($note);
        if ($self && !$validator->declared) {
            throw new \moodle_exception('validatordeclarefirst', 'report_evidencereporter');
        }
        if (!$self) {
            require_capability(self::CAPABILITY, \context_system::instance());
            if ($note === '') {
                throw new \moodle_exception('validatorconfirmnoteneeded', 'report_evidencereporter');
            }
        }
        if ($unanswered = self::unanswered(self::get($validationid))) {
            throw new \moodle_exception(
                'validatorconfirmunanswered',
                'report_evidencereporter',
                '',
                implode(' ', $unanswered)
            );
        }
        $DB->update_record(self::VALIDATORS, (object) [
            'id' => $validatorid,
            'confirmed' => 1,
            'timeconfirmed' => time(),
            'confirmedby' => (int) $USER->id,
            'confirmhash' => self::reviewed_hash(self::get($validationid)),
            'confirmnote' => $self ? '' : $note,
        ]);
        if (!$self && $draftitemid) {
            file_save_draft_area_files(
                $draftitemid,
                \context_system::instance()->id,
                'report_evidencereporter',
                self::CONFIRM_FILEAREA,
                $validatorid,
                ['subdirs' => 0, 'maxfiles' => 5]
            );
        }
        self::touch($validationid);
        notifications::validator_confirmed($validationid);
    }

    /**
     * Files kept with a validator's confirmation (for example a signed report).
     *
     * @param int $validatorid
     * @return \stored_file[]
     */
    public static function confirmation_files(int $validatorid): array {
        $fs = get_file_storage();
        return array_values($fs->get_area_files(
            \context_system::instance()->id,
            'report_evidencereporter',
            self::CONFIRM_FILEAREA,
            $validatorid,
            'filename',
            false
        ));
    }

    /**
     * Validations the user is a validator on, newest first.
     *
     * @param int $userid
     * @return stdClass[] Validation records, each with validatorid
     */
    public static function for_validator(int $userid): array {
        global $DB;
        return array_values($DB->get_records_sql(
            "SELECT v.*, r.id AS validatorid
               FROM {" . self::TABLE . "} v
               JOIN {" . self::VALIDATORS . "} r ON r.validationid = v.id
              WHERE r.userid = :userid
           ORDER BY v.timecreated DESC, v.id DESC",
            ['userid' => $userid]
        ));
    }

    /**
     * Delete a draft validation and everything on it.
     *
     * @param int $validationid
     */
    public static function delete(int $validationid): void {
        global $DB;
        self::require_draft($validationid);
        $DB->delete_records(self::JUDGEMENTS, ['validationid' => $validationid]);
        $DB->delete_records(self::CHECKS, ['validationid' => $validationid]);
        foreach (self::get_validators($validationid) as $validator) {
            get_file_storage()->delete_area_files(
                \context_system::instance()->id,
                'report_evidencereporter',
                self::CONFIRM_FILEAREA,
                (int) $validator->id
            );
        }
        $DB->delete_records(self::VALIDATORS, ['validationid' => $validationid]);
        get_file_storage()->delete_area_files(
            \context_system::instance()->id,
            'report_evidencereporter',
            findings_import::FILEAREA,
            $validationid
        );
        validation_documents::delete_all($validationid);
        $DB->delete_records(self::FINDINGS, ['validationid' => $validationid]);
        $DB->delete_records(self::TABLE, ['id' => $validationid]);
    }
}
