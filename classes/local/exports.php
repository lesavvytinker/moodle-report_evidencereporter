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
 * Export register: every evidence pack, bulk download and sample download made, who made it, what it covered, how it
 * was redacted, and its SHA-256 checksum, so an RTO can show what was sent to an auditor and when, and check that a
 * file it's handed back is exactly what it sent.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exports {
    /** @var string Register table. */
    public const TABLE = 'report_evidencereporter_exp';
    /** @var string A single learner's evidence pack. */
    public const TYPE_PACK = 'pack';
    /** @var string A bulk download of packs or summaries. */
    public const TYPE_BULK = 'bulk';
    /** @var string A validation sample's download. */
    public const TYPE_SAMPLE = 'sample';
    /** @var string A unit's audit pack, from the compliance dashboard. */
    public const TYPE_UNIT = 'unit';
    /** @var string[] All types. */
    public const TYPES = [self::TYPE_PACK, self::TYPE_BULK, self::TYPE_SAMPLE, self::TYPE_UNIT];

    /**
     * Record an export.
     *
     * @param string $type
     * @param string $zippath The file as exported
     * @param string $filename
     * @param array $details description, learnerid, sampleid, learners, includefeedback, manifest (its content), and
     *     redaction flags redactname, redactusername, redactstaff
     * @return int Register entry ID
     */
    public static function log(string $type, string $zippath, string $filename, array $details): int {
        global $DB, $USER;
        return (int) $DB->insert_record(self::TABLE, (object) [
            'type' => in_array($type, self::TYPES, true) ? $type : self::TYPE_PACK,
            'userid' => (int) $USER->id,
            'learnerid' => (int) ($details['learnerid'] ?? 0),
            'sampleid' => (int) ($details['sampleid'] ?? 0),
            'description' => (string) ($details['description'] ?? ''),
            'learners' => (int) ($details['learners'] ?? 0),
            'redactname' => (int) !empty($details['redactname']),
            'redactusername' => (int) !empty($details['redactusername']),
            'redactstaff' => (int) !empty($details['redactstaff']),
            'includefeedback' => (int) !empty($details['includefeedback']),
            'filename' => \core_text::substr($filename, 0, 255),
            'filesize' => (int) filesize($zippath),
            'sha256' => hash_file('sha256', $zippath),
            'manifestsha256' => isset($details['manifest']) ? hash('sha256', (string) $details['manifest']) : null,
            'timecreated' => time(),
        ]);
    }

    /**
     * Who an export was sent to, and why (e.g. "ASQA audit, January 2027, auditor J. Smith").
     *
     * @param int $id
     * @param string $sentto
     */
    public static function set_sent_to(int $id, string $sentto): void {
        global $DB, $USER;
        $DB->update_record(self::TABLE, (object) ['id' => $id, 'sentto' => trim($sentto), 'notedby' => (int) $USER->id,
            'timenoted' => time()]);
    }

    /**
     * Register entries, newest first.
     *
     * @param array $filters type, from, to (timestamps), learnerid
     * @return stdClass[]
     */
    public static function get_all(array $filters = []): array {
        global $DB;
        $where = ['1 = 1'];
        $params = [];
        if (!empty($filters['type']) && in_array($filters['type'], self::TYPES, true)) {
            $where[] = 'type = :type';
            $params['type'] = $filters['type'];
        }
        if (!empty($filters['from'])) {
            $where[] = 'timecreated >= :from';
            $params['from'] = (int) $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'timecreated < :to';
            $params['to'] = (int) $filters['to'];
        }
        if (!empty($filters['learnerid'])) {
            $where[] = 'learnerid = :learnerid';
            $params['learnerid'] = (int) $filters['learnerid'];
        }
        return array_values($DB->get_records_select(self::TABLE, implode(' AND ', $where), $params, 'timecreated DESC, id DESC'));
    }

    /**
     * The register entries for a file: matching its checksum means it's exactly the file exported.
     *
     * @param string $path
     * @return stdClass[]
     */
    public static function find_file(string $path): array {
        global $DB;
        return array_values($DB->get_records(self::TABLE, ['sha256' => hash_file('sha256', $path)], 'timecreated ASC'));
    }

    /**
     * A register entry for display and download.
     *
     * @param stdClass $entry
     * @return array label => plain text
     */
    public static function row(stdClass $entry): array {
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $name = function (int $userid): string {
            if (!$userid) {
                return '';
            }
            $user = \core_user::get_user($userid);
            return $user ? fullname($user) : '';
        };
        $redaction = array_filter([
            $entry->redactname ? $str('exportredactname') : null,
            $entry->redactusername ? $str('exportredactusername') : null,
            $entry->redactstaff ? $str('exportredactstaff') : null,
        ]);
        return [
            $str('exportwhen') => dates::datetime((int) $entry->timecreated),
            $str('exportby') => $name((int) $entry->userid),
            $str('exporttype') => $str('exporttype_' . $entry->type),
            $str('exportlearner') => $entry->learnerid ? $name((int) $entry->learnerid)
                : $str('exportlearners', (int) $entry->learners),
            $str('exportcovers') => (string) $entry->description,
            $str('exportredaction') => $redaction ? implode(', ', $redaction) : get_string('none'),
            $str('includefeedback') => get_string($entry->includefeedback ? 'yes' : 'no'),
            $str('exportfile') => $entry->filename . ' (' . display_size((int) $entry->filesize) . ')',
            'SHA-256' => $entry->sha256,
            $str('exportmanifest') => (string) $entry->manifestsha256,
            $str('exportsentto') => (string) $entry->sentto,
        ];
    }
}
