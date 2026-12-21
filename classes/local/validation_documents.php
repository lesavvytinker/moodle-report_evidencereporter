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
use stored_file;

/**
 * Supporting documents kept with a validation or pre-use review: an external validator's filled-in review sheet or
 * report, their email, marked samples and so on. They're added while the record is a draft (by whoever records
 * validations, or by a validator named on it) and are part of what's fingerprinted, so once it's finalised they're
 * locked: a file changed or removed afterwards shows as a changed record.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_documents {
    /** @var string File area (item id: the validation). */
    public const FILEAREA = 'validationdocs';
    /** @var int Most files on one record. */
    public const MAXFILES = 20;

    /**
     * Options for the file manager.
     *
     * @return array
     */
    public static function options(): array {
        return ['subdirs' => 0, 'maxfiles' => self::MAXFILES, 'maxbytes' => 0, 'accepted_types' => '*'];
    }

    /**
     * A validation's documents, by name.
     *
     * @param int $validationid
     * @return stored_file[]
     */
    public static function get(int $validationid): array {
        return array_values(get_file_storage()->get_area_files(
            \context_system::instance()->id,
            'report_evidencereporter',
            self::FILEAREA,
            $validationid,
            'filename',
            false
        ));
    }

    /**
     * Prepare a draft area holding the documents, for the file manager.
     *
     * @param int $validationid
     * @param int|null $draftitemid
     * @return int Draft item ID
     */
    public static function prepare_draft(int $validationid, ?int $draftitemid = null): int {
        $draftitemid = $draftitemid ?? file_get_submitted_draft_itemid('documents');
        file_prepare_draft_area(
            $draftitemid,
            \context_system::instance()->id,
            'report_evidencereporter',
            self::FILEAREA,
            $validationid,
            self::options()
        );
        return (int) $draftitemid;
    }

    /**
     * Save the file manager's files as the documents (draft records only).
     *
     * @param int $validationid
     * @param int $draftitemid
     */
    public static function save_draft(int $validationid, int $draftitemid): void {
        validation::require_draft($validationid);
        $before = self::content($validationid);
        file_save_draft_area_files(
            $draftitemid,
            \context_system::instance()->id,
            'report_evidencereporter',
            self::FILEAREA,
            $validationid,
            self::options()
        );
        if (self::content($validationid) !== $before) {
            validation::touch($validationid);
        }
    }

    /**
     * Add the files in a draft area to the documents, keeping what's there (a validator adding theirs).
     *
     * @param int $validationid
     * @param int $draftitemid
     * @return int Files added
     */
    public static function add_from_draft(int $validationid, int $draftitemid): int {
        global $USER;
        validation::require_draft($validationid);
        $usercontext = \context_user::instance($USER->id);
        $count = 0;
        foreach (get_file_storage()->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false) as $draft) {
            if (count(self::get($validationid)) >= self::MAXFILES) {
                break;
            }
            self::add_stored($validationid, $draft, $draft->get_filename());
            $count++;
        }
        if ($count) {
            validation::touch($validationid);
        }
        return $count;
    }

    /**
     * Keep a copy of a stored file as a document, under a name not already used.
     *
     * @param int $validationid
     * @param stored_file $file
     * @param string $filename
     * @return stored_file
     */
    public static function add_stored(int $validationid, stored_file $file, string $filename): stored_file {
        validation::require_draft($validationid);
        $fs = get_file_storage();
        $contextid = \context_system::instance()->id;
        $filename = clean_filename($filename) ?: 'document';
        $name = $filename;
        for ($n = 2; $fs->file_exists($contextid, 'report_evidencereporter', self::FILEAREA, $validationid, '/', $name); $n++) {
            $dot = strrpos($filename, '.');
            $name = $dot === false ? $filename . ' (' . $n . ')'
                : substr($filename, 0, $dot) . ' (' . $n . ')' . substr($filename, $dot);
        }
        $copy = $fs->create_file_from_storedfile(['contextid' => $contextid, 'component' => 'report_evidencereporter',
            'filearea' => self::FILEAREA, 'itemid' => $validationid, 'filepath' => '/', 'filename' => $name], $file);
        validation::touch($validationid);
        return $copy;
    }

    /**
     * What's fingerprinted: each document's name, size and SHA-1, by name.
     *
     * @param int $validationid
     * @return array[]
     */
    public static function content(int $validationid): array {
        return array_map(fn(stored_file $f) => [
            'filename' => $f->get_filename(),
            'size' => (int) $f->get_filesize(),
            'sha1' => $f->get_contenthash(),
        ], self::get($validationid));
    }

    /**
     * Who added a document, and when.
     *
     * @param stored_file $file
     * @return string
     */
    public static function added_by(stored_file $file): string {
        $user = $file->get_userid() ? \core_user::get_user((int) $file->get_userid()) : null;
        return ($user ? fullname($user) : '-') . ', ' . dates::datetime((int) $file->get_timecreated());
    }

    /**
     * Link to a document.
     *
     * @param stored_file $file
     * @return \moodle_url
     */
    public static function url(stored_file $file): \moodle_url {
        return \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename(),
            true
        );
    }

    /**
     * Whether someone may open a validation's documents: those who record validations, and its validators.
     *
     * @param int $validationid
     * @param int $userid
     * @return bool
     */
    public static function can_view(int $validationid, int $userid): bool {
        global $DB;
        return has_capability(validation::CAPABILITY, \context_system::instance(), $userid)
            || ($userid && $DB->record_exists(validation::VALIDATORS, ['validationid' => $validationid, 'userid' => $userid]));
    }

    /**
     * Remove all of a validation's documents (when a draft is deleted).
     *
     * @param int $validationid
     */
    public static function delete_all(int $validationid): void {
        get_file_storage()->delete_area_files(
            \context_system::instance()->id,
            'report_evidencereporter',
            self::FILEAREA,
            $validationid
        );
    }

    /**
     * A folder name for a record's documents in a download, beside its report.
     *
     * @param string $reportfilename The report's file name
     * @return string
     */
    public static function folder_for(string $reportfilename): string {
        return preg_replace('/\.pdf$/i', '', $reportfilename) . ' - '
            . clean_filename(get_string('vdocs', 'report_evidencereporter'));
    }
}
