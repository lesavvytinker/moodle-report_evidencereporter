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

use context_system;
use stdClass;

/**
 * Course archives: every learner's evidence packs for the units a course delivers, kept at site level so they outlive
 * the course. Made automatically a set number of days after a course ends, or on request; kept at least a set number of
 * years. Each learner's packs are one file, so a learner's data can be removed on its own (privacy requests); the index
 * is built from the records whenever the archive is downloaded.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class archives {
    /** @var string Archives. */
    public const TABLE = 'report_evidencereporter_arc';
    /** @var string Learners in an archive. */
    public const USERS = 'report_evidencereporter_arcu';
    /** @var string File area (system context, item = archive id). */
    public const FILEAREA = 'archive';
    /** @var string Capability to see, make and download archives. */
    public const CAPABILITY = 'report/evidencereporter:archives';
    /** @var int Days after a course ends before it's archived, unless the site sets otherwise. */
    public const AFTER_DAYS = 30;
    /** @var int Years to keep an archive, unless the site sets otherwise. */
    public const KEEP_YEARS = 7;
    /** @var string Made automatically after the course ended. */
    public const AUTO = 'auto';
    /** @var string Made on request. */
    public const MANUAL = 'manual';

    /**
     * An archive.
     *
     * @param int $id
     * @return stdClass|null
     */
    public static function get(int $id): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $id]) ?: null;
    }

    /**
     * Archives, newest first; optionally for one course, or matching a search on the course's name.
     *
     * @param int $courseid
     * @param string $search
     * @return stdClass[]
     */
    public static function get_all(int $courseid = 0, string $search = ''): array {
        global $DB;
        $where = '1 = 1';
        $params = [];
        if ($courseid) {
            $where .= ' AND courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        if (trim($search) !== '') {
            $where .= ' AND (' . $DB->sql_like('coursename', ':s1', false) . ' OR ' . $DB->sql_like('shortname', ':s2', false)
                . ')';
            $params['s1'] = '%' . $DB->sql_like_escape(trim($search)) . '%';
            $params['s2'] = $params['s1'];
        }
        return $DB->get_records_select(self::TABLE, $where, $params, 'timearchived DESC, id DESC');
    }

    /**
     * The learners in an archive.
     *
     * @param int $archiveid
     * @return stdClass[] With fullname (or a note when the account is gone)
     */
    public static function get_users(int $archiveid): array {
        global $DB;
        $rows = $DB->get_records(self::USERS, ['archiveid' => $archiveid], 'id');
        foreach ($rows as $row) {
            $user = \core_user::get_user($row->userid);
            $row->fullname = $user && !$user->deleted ? fullname($user)
                : get_string('archiveusergone', 'report_evidencereporter');
            $row->idnumber = $user ? (string) $user->idnumber : '';
        }
        return $rows;
    }

    /**
     * Days after a course ends before it's archived automatically.
     *
     * @return int
     */
    public static function after_days(): int {
        $days = get_config('report_evidencereporter', 'archivedays');
        return $days === false || $days === '' ? self::AFTER_DAYS : max(0, (int) $days);
    }

    /**
     * Years to keep an archive.
     *
     * @return int
     */
    public static function keep_years(): int {
        $years = (int) get_config('report_evidencereporter', 'archiveyears');
        return $years > 0 ? $years : self::KEEP_YEARS;
    }

    /**
     * Are courses archived automatically after they end?
     *
     * @return bool
     */
    public static function auto_enabled(): bool {
        $setting = get_config('report_evidencereporter', 'archiveauto');
        return $setting === false || (bool) $setting;
    }

    /**
     * The course's learners: everyone enrolled who can be rated on competencies, including ended or suspended
     * enrolments (a course is usually archived after it ends).
     *
     * @param int $courseid
     * @return stdClass[]
     */
    public static function learners(int $courseid): array {
        $users = get_enrolled_users(
            \context_course::instance($courseid),
            'moodle/competency:coursecompetencygradable',
            0,
            'u.*',
            'u.lastname, u.firstname, u.id',
            0,
            0,
            false
        );
        return array_filter($users, fn($u) => !$u->deleted);
    }

    /**
     * Make an archive of a course as the current user: each learner's evidence packs for every unit the course delivers,
     * one file per learner.
     *
     * @param int $courseid
     * @param string $reason auto or manual
     * @param int|null $now
     * @return int The archive's id
     */
    public static function build(int $courseid, string $reason = self::MANUAL, ?int $now = null): int {
        global $DB, $USER;
        \core_php_time_limit::raise(0);
        raise_memory_limit(MEMORY_HUGE);
        $now = $now ?? time();
        $course = get_course($courseid);
        $category = $DB->get_field('course_categories', 'name', ['id' => $course->category]);
        $id = (int) $DB->insert_record(self::TABLE, (object) [
            'courseid' => $courseid,
            'coursename' => \core_text::substr(format_string($course->fullname), 0, 255),
            'shortname' => \core_text::substr(format_string($course->shortname), 0, 255),
            'categoryname' => $category !== false ? \core_text::substr(format_string($category), 0, 255) : '',
            'startdate' => (int) $course->startdate,
            'enddate' => (int) $course->enddate,
            'learners' => 0,
            'size' => 0,
            'reason' => $reason === self::AUTO ? self::AUTO : self::MANUAL,
            'archivedby' => (int) $USER->id,
            'timearchived' => $now,
            'keepuntil' => strtotime('+' . self::keep_years() . ' years', $now),
            'coursedeleted' => 0,
        ]);
        $units = array_keys(marking::get_units($courseid));
        $fs = get_file_storage();
        $contextid = context_system::instance()->id;
        $included = 0;
        $size = 0;
        foreach (self::learners($courseid) as $learner) {
            $identity = identity::from_flags($learner, []);
            $filename = clean_filename($identity->file_label() . '.zip');
            $files = [];
            $status = '';
            foreach ($units as $unitid) {
                try {
                    $scope = scope::for_unit((int) $learner->id, (int) $unitid);
                    $pack = new evidence_pack((int) $learner->id, $scope, true, []);
                    $files[clean_filename($scope->get_file_label() . '.zip')] = $pack->build();
                } catch (\Throwable $e) {
                    $status = get_string('bulkerror', 'report_evidencereporter', $e->getMessage());
                }
                self::reset_caches();
            }
            if ($files) {
                $zippath = make_request_directory() . '/learner.zip';
                if (get_file_packer('application/zip')->archive_to_pathname($files, $zippath)) {
                    $file = $fs->create_file_from_pathname([
                        'contextid' => $contextid,
                        'component' => 'report_evidencereporter',
                        'filearea' => self::FILEAREA,
                        'itemid' => $id,
                        'filepath' => '/',
                        'filename' => $filename,
                        'userid' => $USER->id,
                    ], $zippath);
                    $size += (int) $file->get_filesize();
                    $included++;
                    $status = $status !== '' ? $status : get_string('bulkincluded', 'report_evidencereporter');
                }
            } else if ($status === '') {
                $status = get_string('archivenounits', 'report_evidencereporter');
            }
            $DB->insert_record(self::USERS, (object) ['archiveid' => $id, 'userid' => (int) $learner->id,
                'filename' => $files ? $filename : '', 'status' => \core_text::substr($status, 0, 255)]);
        }
        $DB->update_record(self::TABLE, (object) ['id' => $id, 'learners' => $included, 'size' => $size]);
        return $id;
    }

    /**
     * Free the per-learner caches the evidence packs build up.
     */
    private static function reset_caches(): void {
        terms::use_profile(null);
        attempts::reset_cache();
        grade_adjustment::reset_cache();
        similarity::reset_cache();
        forum_posts::reset_cache();
        source\attendance::reset_cache();
        source\workshop::reset_cache();
        gc_collect_cycles();
    }

    /**
     * Queue an archive of a course, made in the background as the given user.
     *
     * @param int $courseid
     * @param int $userid
     * @param string $reason
     */
    public static function queue(int $courseid, int $userid, string $reason = self::MANUAL): void {
        $task = new \report_evidencereporter\task\archive_course();
        $task->set_userid($userid);
        $task->set_custom_data(['courseid' => $courseid, 'reason' => $reason]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Is an archive of the course waiting to be made?
     *
     * @param int $courseid
     * @return bool
     */
    public static function pending(int $courseid): bool {
        foreach (\core\task\manager::get_adhoc_tasks(\report_evidencereporter\task\archive_course::class) as $task) {
            if ((int) ($task->get_custom_data()->courseid ?? 0) === $courseid) {
                return true;
            }
        }
        return false;
    }

    /**
     * Courses due to be archived automatically: ended at least the set number of days ago (and since automatic archives
     * began), with assessments linked to competencies, and no archive since they ended.
     *
     * @param int|null $now
     * @return int[] course ids
     */
    public static function due_courses(?int $now = null): array {
        global $DB;
        if (!self::auto_enabled()) {
            return [];
        }
        $now = $now ?? time();
        $from = (int) get_config('report_evidencereporter', 'archivefrom');
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT c.id
               FROM {course} c
              WHERE c.id <> :site AND c.enddate > 0 AND c.enddate >= :from AND c.enddate <= :cutoff
                    AND EXISTS (SELECT 1 FROM {course_modules} cm
                                  JOIN {competency_modulecomp} mc ON mc.cmid = cm.id
                                 WHERE cm.course = c.id)
                    AND NOT EXISTS (SELECT 1 FROM {" . self::TABLE . "} a
                                     WHERE a.courseid = c.id AND a.timearchived >= c.enddate)
           ORDER BY c.enddate, c.id",
            ['site' => SITEID, 'from' => $from, 'cutoff' => $now - self::after_days() * DAYSECS]
        ));
    }

    /**
     * Queue archives for every course due (run daily), as the main admin.
     *
     * @param int|null $now
     * @return int Queued
     */
    public static function queue_due(?int $now = null): int {
        $queued = 0;
        foreach (self::due_courses($now) as $courseid) {
            if (!self::pending($courseid)) {
                self::queue($courseid, (int) get_admin()->id, self::AUTO);
                $queued++;
            }
        }
        return $queued;
    }

    /**
     * A course was deleted: mark its archives; if it has none but had results recorded, tell the compliance managers.
     *
     * @param int $courseid
     * @param string $name The course's name
     * @param bool $hadresults
     * @return bool Told
     */
    public static function course_deleted(int $courseid, string $name, bool $hadresults): bool {
        global $DB;
        $archives = $DB->get_records(self::TABLE, ['courseid' => $courseid, 'coursedeleted' => 0]);
        foreach ($archives as $archive) {
            $DB->set_field(self::TABLE, 'coursedeleted', time(), ['id' => $archive->id]);
        }
        if ($archives || !$hadresults) {
            return false;
        }
        $url = new \moodle_url('/report/evidencereporter/archives.php');
        $sent = false;
        $locked = [
            [get_string('archivecourse', 'report_evidencereporter'), $name],
            [get_string('emaill_openarchives', 'report_evidencereporter'), $url],
        ];
        $urlname = get_string('archives', 'report_evidencereporter');
        foreach (notifications::compliance_managers() as $userid) {
            $sent = notifications::send_email('handoff', 'notarchived', $userid, ['course' => $name], $locked, $url, $urlname)
                || $sent;
        }
        return $sent;
    }

    /**
     * An archive's stored files, by file name.
     *
     * @param int $archiveid
     * @return \stored_file[]
     */
    public static function files(int $archiveid): array {
        $contextid = context_system::instance()->id;
        $fs = get_file_storage();
        $stored = $fs->get_area_files($contextid, 'report_evidencereporter', self::FILEAREA, $archiveid, 'filename', false);
        $files = [];
        foreach ($stored as $file) {
            $files[$file->get_filename()] = $file;
        }
        return $files;
    }

    /**
     * The whole archive as one ZIP (every learner's file, an index and a README), logged in the export register.
     *
     * @param int $archiveid
     * @return array [path, filename]
     */
    public static function download(int $archiveid): array {
        global $USER;
        $archive = self::get($archiveid);
        if (!$archive) {
            throw new \moodle_exception('invalidrecord', 'error', '', self::TABLE);
        }
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $files = self::files($archiveid);
        $index = [[terms::get('learner'), get_string('idnumber'), $str('bulkstatus'), $str('bulkfile')]];
        foreach (self::get_users($archiveid) as $row) {
            $index[] = [$row->fullname, $row->idnumber, $row->status, $row->filename];
        }
        $csv = '';
        foreach ($index as $line) {
            $csv .= implode(',', array_map(fn($v) => '"' . str_replace('"', '""', (string) $v) . '"', $line)) . "\r\n";
        }
        $readme = implode("\r\n", [
            $str('archive') . ': ' . $archive->coursename,
            str_repeat('=', 40),
            $str('archivecategory') . ': ' . $archive->categoryname,
            $str('archivedates') . ': ' . ($archive->startdate ? dates::date((int) $archive->startdate) : '-') . ' - '
                . ($archive->enddate ? dates::date((int) $archive->enddate) : '-'),
            $str('archivemade') . ': ' . dates::datetime((int) $archive->timearchived, 'strftimedaydatetime')
                . ' (' . $str('archivereason_' . $archive->reason) . ')',
            $str('archivekeepuntil') . ': ' . dates::date((int) $archive->keepuntil),
            $str('generated') . ': ' . dates::datetime(time(), 'strftimedaydatetime') . ' · ' . fullname($USER),
            '',
            $str('archivereadme'),
        ]) . "\r\n";
        $topack = ['index.csv' => [$csv], 'README.txt' => [$readme]];
        foreach ($files as $name => $file) {
            $topack[$name] = $file;
        }
        $filename = clean_filename($str('archive') . ' - ' . $archive->shortname . ' - '
            . userdate((int) $archive->timearchived, '%Y-%m-%d') . '.zip');
        $zippath = make_request_directory() . '/archive.zip';
        if (!get_file_packer('application/zip')->archive_to_pathname($topack, $zippath)) {
            throw new \moodle_exception('packfailed', 'report_evidencereporter');
        }
        exports::log(exports::TYPE_BULK, $zippath, $filename, [
            'description' => $str('archive') . ' · ' . $archive->coursename,
            'learners' => (int) $archive->learners,
            'manifest' => $csv,
        ]);
        return [$zippath, $filename];
    }

    /**
     * Delete an archive, once it's past its keep-until date.
     *
     * @param int $archiveid
     * @param int|null $now
     */
    public static function delete(int $archiveid, ?int $now = null): void {
        global $DB;
        $archive = self::get($archiveid);
        if (!$archive) {
            return;
        }
        if ((int) $archive->keepuntil > ($now ?? time())) {
            throw new \moodle_exception('archivekeep', 'report_evidencereporter', '', dates::date((int) $archive->keepuntil));
        }
        $contextid = context_system::instance()->id;
        get_file_storage()->delete_area_files($contextid, 'report_evidencereporter', self::FILEAREA, $archiveid);
        $DB->delete_records(self::USERS, ['archiveid' => $archiveid]);
        $DB->delete_records(self::TABLE, ['id' => $archiveid]);
    }

    /**
     * Remove learners from every archive (privacy requests): their files and their rows.
     *
     * @param int[] $userids
     */
    public static function remove_users(array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userids);
        $fs = get_file_storage();
        $contextid = context_system::instance()->id;
        foreach ($DB->get_records_select(self::USERS, "userid $in", $params) as $row) {
            if ($row->filename !== '') {
                $file = $fs->get_file($contextid, 'report_evidencereporter', self::FILEAREA, $row->archiveid, '/', $row->filename);
                $size = 0;
                if ($file) {
                    $size = (int) $file->get_filesize();
                    $file->delete();
                }
                $sql = "UPDATE {" . self::TABLE . "} SET learners = learners - 1, size = size - ? WHERE id = ? AND learners > 0";
                $DB->execute($sql, [$size, $row->archiveid]);
            }
            $DB->delete_records(self::USERS, ['id' => $row->id]);
        }
    }

    /**
     * Staff who made an archive become anonymous.
     *
     * @param int[] $userids
     */
    public static function anonymise_staff(array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userids);
        $DB->set_field_select(self::TABLE, 'archivedby', 0, "archivedby $in", $params);
    }
}
