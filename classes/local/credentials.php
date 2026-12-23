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
 * Assessor credentials, read from custom user profile fields.
 *
 * The site chooses which profile fields hold credentials (e.g. training and assessment qualification, vocational
 * competency, industry currency) and, optionally, a date field holding when the assessor's currency is next due for
 * review. Documents then show those values beside the assessor, and flag evidence judged after the due date.
 *
 * Values are the ones held now, not a history: the source of truth (usually the student management system) keeps
 * the full record. Each field's own visibility setting is respected, so a field set to "Not visible" only shows to
 * users who can see hidden profile details.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class credentials {
    /** Currency is current on the date. */
    public const CURRENT = 'current';
    /** Currency review was overdue on the date. */
    public const LAPSED = 'lapsed';
    /** The due date field is set up but empty for this assessor. */
    public const MISSING = 'missing';

    /** @var array userid => profile field objects keyed by shortname, for this request. */
    private static array $cache = [];

    /**
     * Shortnames of the profile fields chosen as credentials, in the site's profile field order.
     *
     * @return string[]
     */
    public static function field_shortnames(): array {
        $config = (string) get_config('report_evidencereporter', 'credentialfields');
        return array_values(array_filter(array_map('trim', explode(',', $config)), fn($s) => $s !== ''));
    }

    /**
     * Shortname of the date field holding when currency is next due for review ('' for none).
     *
     * @return string
     */
    public static function due_shortname(): string {
        return trim((string) get_config('report_evidencereporter', 'credentialduefield'));
    }

    /**
     * Is anything set up?
     *
     * @return bool
     */
    public static function enabled(): bool {
        return self::field_shortnames() || self::due_shortname() !== '';
    }

    /**
     * Every custom profile field, for the settings page: shortname => name.
     *
     * @return array
     */
    public static function field_choices(): array {
        global $DB;
        $choices = [];
        foreach ($DB->get_records('user_info_field', null, 'categoryid, sortorder', 'id, shortname, name') as $field) {
            $choices[$field->shortname] = format_string($field->name, true, ['context' => \context_system::instance()])
                . ' (' . $field->shortname . ')';
        }
        return $choices;
    }

    /**
     * Date profile fields, for the settings page: shortname => name, with "None" first.
     *
     * @return array
     */
    public static function date_field_choices(): array {
        global $DB;
        $choices = ['' => get_string('none')];
        $fields = $DB->get_records('user_info_field', ['datatype' => 'datetime'], 'categoryid, sortorder', 'id, shortname, name');
        foreach ($fields as $field) {
            $choices[$field->shortname] = format_string($field->name, true, ['context' => \context_system::instance()])
                . ' (' . $field->shortname . ')';
        }
        return $choices;
    }

    /**
     * The assessor's profile fields that this viewer may see, keyed by shortname.
     *
     * @param int $userid
     * @return array shortname => \profile_field_base
     */
    private static function user_fields(int $userid): array {
        global $CFG;
        if (!array_key_exists($userid, self::$cache)) {
            require_once($CFG->dirroot . '/user/profile/lib.php');
            $wanted = array_flip(self::field_shortnames());
            if (self::due_shortname() !== '') {
                $wanted[self::due_shortname()] = true;
            }
            $fields = [];
            if ($wanted && \core_user::get_user($userid)) {
                foreach (profile_get_user_fields_with_data($userid) as $field) {
                    $shortname = (string) $field->field->shortname;
                    if (isset($wanted[$shortname]) && $field->is_visible()) {
                        $fields[$shortname] = $field;
                    }
                }
            }
            self::$cache[$userid] = $fields;
        }
        return self::$cache[$userid];
    }

    /**
     * The assessor's credentials as label => plain-text value, in the order chosen. Empty values are left out.
     *
     * @param int $userid
     * @return array
     */
    public static function values(int $userid): array {
        if (!$userid) {
            return [];
        }
        $fields = self::user_fields($userid);
        $result = [];
        foreach (self::field_shortnames() as $shortname) {
            if (empty($fields[$shortname]) || $fields[$shortname]->is_empty()) {
                continue;
            }
            $field = $fields[$shortname];
            $label = format_string($field->field->name, true, ['context' => \context_system::instance()]);
            $result[$label] = self::plain_value($field);
        }
        return $result;
    }

    /**
     * A field's value as plain text.
     *
     * @param \profile_field_base $field
     * @return string
     */
    private static function plain_value(\profile_field_base $field): string {
        switch ($field->field->datatype) {
            case 'datetime':
                return dates::date((int) $field->data);
            case 'checkbox':
                return get_string(empty($field->data) ? 'no' : 'yes');
            default:
                // Text areas hold HTML; everything else is formatted by its own field type.
                return trim(preg_replace('/\s+/', ' ', html_to_text((string) $field->display_data(), 0, false)));
        }
    }

    /**
     * Was the assessor's currency current when they made a judgement?
     *
     * @param int $userid
     * @param int $time When the judgement or evidence was recorded
     * @return string|null One of the constants, or null when no due date field is set up (or this viewer can't see it)
     */
    public static function status(int $userid, int $time): ?string {
        $due = self::due_shortname();
        if (!$userid || $due === '') {
            return null;
        }
        $fields = self::user_fields($userid);
        if (!array_key_exists($due, $fields)) {
            // Either the field doesn't exist any more or this viewer may not see it.
            return null;
        }
        $duedate = (int) $fields[$due]->data;
        if ($duedate <= 0) {
            return self::MISSING;
        }
        // The due date is a day: currency holds until the end of it.
        $endofday = usergetmidnight($duedate) + DAYSECS - 1;
        return $time > $endofday ? self::LAPSED : self::CURRENT;
    }

    /**
     * When someone's currency is next due for review.
     *
     * @param int $userid
     * @return int 0 when there's no date, or this viewer can't see it
     */
    public static function due(int $userid): int {
        $due = self::due_shortname();
        $fields = $userid && $due !== '' ? self::user_fields($userid) : [];
        return isset($fields[$due]) ? max(0, (int) $fields[$due]->data) : 0;
    }

    /**
     * Everything to show beside an assessor's name.
     *
     * @param int $userid The assessor (0 when unknown)
     * @param int $time When the judgement or evidence was recorded
     * @return stdClass text (one line, '' for nothing), status (or null), statustext, lapsed (bool), missing (bool)
     */
    public static function for_assessor(int $userid, int $time): stdClass {
        $result = (object) ['text' => '', 'status' => null, 'statustext' => '', 'lapsed' => false, 'missing' => false];
        if (!$userid || !self::enabled()) {
            return $result;
        }
        $parts = [];
        foreach (self::values($userid) as $label => $value) {
            $parts[] = $label . ': ' . $value;
        }
        $result->text = implode('; ', $parts);
        $result->status = self::status($userid, $time);
        if ($result->status === self::LAPSED) {
            $result->lapsed = true;
            $result->statustext = get_string('credentiallapsed', 'report_evidencereporter');
        } else if ($result->status === self::MISSING) {
            $result->missing = true;
            $result->statustext = get_string('credentialmissing', 'report_evidencereporter');
        }
        return $result;
    }

    /**
     * One line of plain text for exports and PDFs: credentials, then any warning.
     *
     * @param int $userid
     * @param int $time
     * @return string
     */
    public static function plain(int $userid, int $time): string {
        $info = self::for_assessor($userid, $time);
        return implode(' - ', array_filter([$info->text, $info->statustext], fn($s) => $s !== ''));
    }

    /**
     * Reset the request cache (for unit tests, and after profile data changes).
     */
    public static function reset_cache(): void {
        self::$cache = [];
    }
}
