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
 * An archive is recorded when it's asked for and made in the background, a learner at a time, so if the work is
 * interrupted it carries on where it stopped. It's complete only when every learner is in it. Downloads of a whole archive
 * are made in the background too, split into parts by size, and kept for a few days in the file area of whoever asked.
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
    /** @var string File area for prepared downloads (context of the user who asked, item = archive id). */
    public const DOWNLOADAREA = 'archivedownload';
    /** @var int Days to keep a prepared download. */
    public const DOWNLOAD_DAYS = 7;
    /** @var int Largest size of one part of a download, in MB, unless the site sets otherwise. */
    public const PART_MB = 2048;
    /** @var int Times to try the learners that couldn't be included, before leaving it to someone. */
    public const MAX_ATTEMPTS = 5;
    /** @var string Still being made (or waiting to be). */
    public const BUILDING = 'building';
    /** @var string Every learner is in it. */
    public const COMPLETE = 'complete';
    /** @var string Finished, but some learners (or some of their units) couldn't be included. */
    public const INCOMPLETE = 'incomplete';
    /** @var int Made before 0.81.0 for a course with group assignments: the groups' submitted work isn't in it. */
    public const GROUPS_MISSING = 1;
    /** @var int Made before 0.81.0 for a course since deleted: there's no telling whether it had group assignments. */
    public const GROUPS_UNKNOWN = 2;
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
     * Largest size of one part of a download, in bytes.
     *
     * @return int
     */
    public static function part_size(): int {
        $mb = (int) get_config('report_evidencereporter', 'archivepartsize');
        return ($mb > 0 ? $mb : self::PART_MB) * 1024 * 1024;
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
     * Record a new archive of a course, ready to be made with {@see self::run()}.
     *
     * @param int $courseid
     * @param string $reason auto or manual
     * @param int $userid Who asked for it
     * @param int|null $now
     * @return int The archive's id
     */
    public static function create(int $courseid, string $reason, int $userid, ?int $now = null): int {
        global $DB;
        $now = $now ?? time();
        $course = get_course($courseid);
        $category = $DB->get_field('course_categories', 'name', ['id' => $course->category]);
        return (int) $DB->insert_record(self::TABLE, (object) [
            'courseid' => $courseid,
            'coursename' => \core_text::substr(format_string($course->fullname), 0, 255),
            'shortname' => \core_text::substr(format_string($course->shortname), 0, 255),
            'categoryname' => $category !== false ? \core_text::substr(format_string($category), 0, 255) : '',
            'startdate' => (int) $course->startdate,
            'enddate' => (int) $course->enddate,
            'learners' => 0,
            'total' => 0,
            'size' => 0,
            'reason' => $reason === self::AUTO ? self::AUTO : self::MANUAL,
            'status' => self::BUILDING,
            'attempts' => 0,
            'archivedby' => $userid,
            'timearchived' => $now,
            'timecompleted' => 0,
            'outdated' => 0,
            'keepuntil' => strtotime('+' . self::keep_years() . ' years', $now),
            'coursedeleted' => 0,
        ]);
    }

    /**
     * Make an archive of a course now, as the current user: each learner's evidence packs for every unit the course
     * delivers, one file per learner.
     *
     * @param int $courseid
     * @param string $reason auto or manual
     * @param int|null $now
     * @return int The archive's id
     */
    public static function build(int $courseid, string $reason = self::MANUAL, ?int $now = null): int {
        global $USER;
        $id = self::create($courseid, $reason, (int) $USER->id, $now);
        self::run($id);
        return $id;
    }

    /**
     * Make a recorded archive, or carry on with one that was interrupted: learners already in it are left alone, then
     * those not reached yet are added, then those that failed before are tried again.
     *
     * @param int $archiveid
     * @param int $askedby Someone who asked for it to be tried again, to tell how it went
     */
    public static function run(int $archiveid, int $askedby = 0): void {
        global $DB;
        $archive = self::get($archiveid);
        if (!$archive || $archive->status === self::COMPLETE || $archive->coursedeleted) {
            return;
        }
        \core_php_time_limit::raise(0);
        raise_memory_limit(MEMORY_HUGE);
        $courseid = (int) $archive->courseid;
        $learners = self::learners($courseid);
        $DB->update_record(self::TABLE, (object) ['id' => $archiveid, 'status' => self::BUILDING,
            'attempts' => (int) $archive->attempts + 1, 'total' => count($learners)]);

        $rows = [];
        foreach ($DB->get_records(self::USERS, ['archiveid' => $archiveid]) as $row) {
            $rows[(int) $row->userid] = $row;
        }
        // Learners who failed last: one whose evidence stops the task altogether can't hold up the others.
        $todo = array_filter($learners, fn($l) => !isset($rows[(int) $l->id]));
        $todo += array_filter($learners, fn($l) => !empty($rows[(int) $l->id]->failed));
        $units = $todo ? array_keys(marking::get_units($courseid)) : [];
        foreach ($todo as $learner) {
            $before = self::temp_dirs();
            self::add_learner($archiveid, $learner, $units, $rows[(int) $learner->id] ?? null);
            self::clear_temp($before);
            self::update_totals($archiveid);
        }
        self::finish($archiveid, false, $askedby);
    }

    /**
     * Put one learner's evidence packs in an archive. Whatever goes wrong is noted against the learner, not thrown.
     *
     * @param int $archiveid
     * @param stdClass $learner
     * @param int[] $units
     * @param stdClass|null $row Their row, when this isn't the first try
     */
    private static function add_learner(int $archiveid, stdClass $learner, array $units, ?stdClass $row): void {
        global $DB, $USER;
        // Noted as not included before starting, so that stands if the task is stopped partway through.
        $interrupted = get_string('archiveinterrupted', 'report_evidencereporter');
        if ($row) {
            $DB->update_record(self::USERS, (object) ['id' => $row->id, 'failed' => 1, 'status' => $interrupted]);
        } else {
            $row = (object) ['archiveid' => $archiveid, 'userid' => (int) $learner->id, 'filename' => '',
                'status' => $interrupted, 'failed' => 1];
            $row->id = $DB->insert_record(self::USERS, $row);
        }
        $files = [];
        $error = '';
        foreach ($units as $unitid) {
            try {
                $scope = scope::for_unit((int) $learner->id, (int) $unitid);
                $pack = new evidence_pack((int) $learner->id, $scope, true, []);
                $files[clean_filename($scope->get_file_label() . '.zip')] = $pack->build();
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
            self::reset_caches();
        }
        $filename = (string) $row->filename;
        if ($files) {
            try {
                $filename = self::store_learner($archiveid, $learner, $files, $filename);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        if ($error !== '') {
            $status = get_string('bulkerror', 'report_evidencereporter', $error);
        } else {
            $status = get_string($files ? 'bulkincluded' : 'archivenounits', 'report_evidencereporter');
        }
        $DB->update_record(self::USERS, (object) ['id' => $row->id, 'filename' => $filename,
            'failed' => $error !== '' ? 1 : 0, 'status' => \core_text::substr($status, 0, 255)]);
    }

    /**
     * Store a learner's packs as one file, in place of any file already kept for them.
     *
     * @param int $archiveid
     * @param stdClass $learner
     * @param array $files name => path
     * @param string $existing The name of the file kept for them so far, or ''
     * @return string The file's name
     */
    private static function store_learner(int $archiveid, stdClass $learner, array $files, string $existing): string {
        global $DB, $USER;
        $zippath = make_request_directory() . '/learner.zip';
        if (!get_file_packer('application/zip')->archive_to_pathname($files, $zippath, false)) {
            throw new \moodle_exception('packfailed', 'report_evidencereporter');
        }
        $filename = $existing;
        if ($filename === '') {
            $label = identity::from_flags($learner, [])->file_label();
            $filename = clean_filename($label . '.zip');
            // Two learners can share a name and ID number.
            if ($DB->record_exists(self::USERS, ['archiveid' => $archiveid, 'filename' => $filename])) {
                $filename = clean_filename($label . ' ' . (int) $learner->id . '.zip');
            }
        }
        $fs = get_file_storage();
        $contextid = context_system::instance()->id;
        $old = $fs->get_file($contextid, 'report_evidencereporter', self::FILEAREA, $archiveid, '/', $filename);
        if ($old) {
            $old->delete();
        }
        $fs->create_file_from_pathname([
            'contextid' => $contextid,
            'component' => 'report_evidencereporter',
            'filearea' => self::FILEAREA,
            'itemid' => $archiveid,
            'filepath' => '/',
            'filename' => $filename,
            'userid' => $USER->id,
        ], $zippath);
        return $filename;
    }

    /**
     * Bring an archive's count of learners included, and its size, up to date.
     *
     * @param int $archiveid
     */
    private static function update_totals(int $archiveid): void {
        global $DB;
        $size = 0;
        foreach (self::files($archiveid) as $file) {
            $size += (int) $file->get_filesize();
        }
        $included = $DB->count_records_select(self::USERS, "archiveid = ? AND filename <> ''", [$archiveid]);
        $DB->update_record(self::TABLE, (object) ['id' => $archiveid, 'learners' => $included, 'size' => $size]);
    }

    /**
     * Learners whose evidence couldn't be included, or not all of it.
     *
     * @param int $archiveid
     * @return int
     */
    public static function failed(int $archiveid): int {
        global $DB;
        return $DB->count_records(self::USERS, ['archiveid' => $archiveid, 'failed' => 1]);
    }

    /**
     * Mark an archive complete or incomplete, and tell people.
     *
     * @param int $archiveid
     * @param bool $stopped It was stopped before every learner was reached
     * @param int $askedby Someone who asked for it to be tried again
     */
    private static function finish(int $archiveid, bool $stopped = false, int $askedby = 0): void {
        global $DB;
        self::update_totals($archiveid);
        $complete = !$stopped && !self::failed($archiveid);
        $DB->update_record(self::TABLE, (object) ['id' => $archiveid,
            'status' => $complete ? self::COMPLETE : self::INCOMPLETE, 'timecompleted' => $complete ? time() : 0]);
        self::notify(self::get($archiveid), $askedby);
    }

    /**
     * Tell people an archive is ready, or that it's incomplete: whoever asked for it, or for an automatic archive the
     * compliance managers (only when there's a problem, and when it's put right). Once each, but someone who asked for it
     * to be tried again is always told.
     *
     * @param stdClass $archive
     * @param int $askedby
     */
    private static function notify(stdClass $archive, int $askedby = 0): void {
        $complete = $archive->status === self::COMPLETE;
        $auto = $archive->reason === self::AUTO;
        $recipients = $auto ? notifications::compliance_managers() : [(int) $archive->archivedby];
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $url = new \moodle_url('/report/evidencereporter/archives.php', ['id' => $archive->id]);
        $key = 'archive:' . $archive->id;
        foreach (array_unique(array_filter(array_merge($recipients, [$askedby]))) as $userid) {
            $told = notifications::sent('archive', $key, $userid, self::INCOMPLETE);
            $already = notifications::sent('archive', $key, $userid, $archive->status);
            if ($userid !== $askedby && ($already || ($complete && $auto && !$told))) {
                continue;
            }
            $locked = [
                [$str('archivecourse'), $archive->coursename],
                [$str('archivelearners'), $str('bulkcounts', ['included' => $archive->learners, 'total' => $archive->total])],
                [$str('emaill_openarchive'), $url],
            ];
            $email = $complete ? 'archiveready' : 'archiveincomplete';
            if (
                notifications::send_email(
                    'handoff',
                    $email,
                    $userid,
                    ['course' => $archive->coursename],
                    $locked,
                    $url,
                    $str('archive')
                )
            ) {
                notifications::log('archive', $key, $userid, $archive->status);
            }
        }
    }

    /**
     * The temporary folders this request has made so far.
     *
     * @return string[]
     */
    private static function temp_dirs(): array {
        return glob(get_request_storage_directory() . '/*', GLOB_ONLYDIR) ?: [];
    }

    /**
     * Delete the temporary folders made since: otherwise they'd stay until the whole task ends, and a big course would
     * fill the disk.
     *
     * @param string[] $before {@see self::temp_dirs()} from before
     */
    private static function clear_temp(array $before): void {
        foreach (array_diff(self::temp_dirs(), $before) as $dir) {
            remove_dir($dir);
        }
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
     * Record an archive of a course and queue it, to be made in the background as the given user.
     *
     * @param int $courseid
     * @param int $userid
     * @param string $reason
     * @return int The archive's id, or 0 when one is already being made
     */
    public static function queue(int $courseid, int $userid, string $reason = self::MANUAL): int {
        if (self::pending($courseid)) {
            return 0;
        }
        $id = self::create($courseid, $reason, $userid);
        self::queue_task($id, $courseid, $userid);
        return $id;
    }

    /**
     * Queue the background task for a recorded archive.
     *
     * @param int $archiveid
     * @param int $courseid
     * @param int $userid
     * @param int $askedby Someone who asked for it to be tried again
     */
    private static function queue_task(int $archiveid, int $courseid, int $userid, int $askedby = 0): void {
        $task = new \report_evidencereporter\task\archive_course();
        $task->set_userid($userid);
        $task->set_custom_data(['archiveid' => $archiveid, 'courseid' => $courseid, 'askedby' => $askedby]);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Can an archive be tried again: it isn't complete, nothing is working on it, and the course is still there?
     *
     * @param stdClass $archive
     * @return bool
     */
    public static function can_retry(stdClass $archive): bool {
        global $DB;
        return $archive->status !== self::COMPLETE && !$archive->coursedeleted
            && $DB->record_exists('course', ['id' => $archive->courseid]) && !self::pending((int) $archive->courseid);
    }

    /**
     * Try an unfinished archive again, because someone asked.
     *
     * @param int $archiveid
     * @param int $userid
     * @return bool Queued
     */
    public static function retry(int $archiveid, int $userid): bool {
        global $DB;
        $archive = self::get($archiveid);
        if (!$archive || !self::can_retry($archive)) {
            return false;
        }
        $DB->update_record(self::TABLE, (object) ['id' => $archiveid, 'status' => self::BUILDING, 'attempts' => 0]);
        self::queue_task($archiveid, (int) $archive->courseid, $userid, $userid);
        return true;
    }

    /**
     * The newer archive that makes up for one missing its group assignments' work.
     *
     * @param stdClass $archive
     * @return stdClass|null The newer archive, finished or not
     */
    public static function replacement(stdClass $archive): ?stdClass {
        global $DB;
        $newer = $DB->get_records_select(
            self::TABLE,
            'courseid = ? AND outdated = 0 AND id > ? AND coursedeleted = ?',
            [$archive->courseid, $archive->id, $archive->coursedeleted],
            'id DESC',
            '*',
            0,
            1
        );
        return $newer ? reset($newer) : null;
    }

    /**
     * Courses whose only archives are missing their group assignments' work, and can be archived again.
     *
     * @return int[]
     */
    public static function courses_to_remake(): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT a.courseid
               FROM {" . self::TABLE . "} a
               JOIN {course} c ON c.id = a.courseid
              WHERE a.outdated = :missing AND a.coursedeleted = 0
                    AND NOT EXISTS (SELECT 1 FROM {" . self::TABLE . "} n
                                     WHERE n.courseid = a.courseid AND n.outdated = 0 AND n.id > a.id)
           ORDER BY a.courseid",
            ['missing' => self::GROUPS_MISSING]
        ));
    }

    /**
     * Queue new archives for the courses in {@see self::courses_to_remake()}. The old ones are kept.
     *
     * @param int $userid
     * @return int Queued
     */
    public static function remake(int $userid): int {
        return count(array_filter(self::courses_to_remake(), fn($courseid) => self::queue($courseid, $userid)));
    }

    /**
     * Is an archive of the course waiting to be made, or being made? (A task Moodle has given up on doesn't count.)
     *
     * @param int $courseid
     * @return bool
     */
    public static function pending(int $courseid): bool {
        foreach (\core\task\manager::get_adhoc_tasks(\report_evidencereporter\task\archive_course::class) as $task) {
            if ((int) ($task->get_custom_data()->courseid ?? 0) === $courseid && $task->get_attempts_available() !== 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The latest unfinished archive of a course.
     *
     * @param int $courseid
     * @return int Its id, or 0
     */
    public static function unfinished(int $courseid): int {
        global $DB;
        return (int) $DB->get_field_sql(
            "SELECT MAX(id) FROM {" . self::TABLE . "} WHERE courseid = ? AND status <> ? AND coursedeleted = 0",
            [$courseid, self::COMPLETE]
        );
    }

    /**
     * Unfinished archives nothing is working on (run daily): try them again, up to {@see self::MAX_ATTEMPTS} times, then
     * leave them as incomplete and tell people.
     *
     * @return int Queued
     */
    public static function resume_unfinished(): int {
        global $DB;
        $queued = 0;
        foreach ($DB->get_records_select(self::TABLE, 'status <> ? AND coursedeleted = 0', [self::COMPLETE], 'id') as $archive) {
            if (!self::can_retry($archive)) {
                continue;
            }
            if ((int) $archive->attempts < self::MAX_ATTEMPTS) {
                $user = $archive->archivedby ? \core_user::get_user($archive->archivedby) : null;
                $active = $user && !$user->deleted && !$user->suspended;
                self::queue_task(
                    (int) $archive->id,
                    (int) $archive->courseid,
                    (int) ($active ? $user->id : get_admin()->id)
                );
                $queued++;
            } else if ($archive->status === self::BUILDING) {
                self::finish((int) $archive->id, true);
            }
        }
        return $queued;
    }

    /**
     * Courses due to be archived automatically: ended at least the set number of days ago (and since automatic archives
     * began), with assessments linked to competencies, and no archive since they ended. Unfinished archives are left to
     * {@see self::resume_unfinished()}.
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
            if (self::queue($courseid, (int) get_admin()->id, self::AUTO)) {
                $queued++;
            }
        }
        return $queued;
    }

    /**
     * A course was deleted: mark its archives (one still being made stays incomplete); if none is complete but it had
     * results recorded, tell the compliance managers.
     *
     * @param int $courseid
     * @param string $name The course's name
     * @param bool $hadresults
     * @return bool Told
     */
    public static function course_deleted(int $courseid, string $name, bool $hadresults): bool {
        global $DB;
        $archives = $DB->get_records(self::TABLE, ['courseid' => $courseid, 'coursedeleted' => 0]);
        $complete = false;
        $partial = null;
        foreach ($archives as $archive) {
            $whole = $archive->status === self::COMPLETE && (int) $archive->outdated !== self::GROUPS_MISSING;
            $complete = $complete || $whole;
            $partial = $whole ? $partial : $archive;
            $DB->update_record(self::TABLE, (object) ['id' => $archive->id, 'coursedeleted' => time(),
                'status' => $archive->status === self::BUILDING ? self::INCOMPLETE : $archive->status]);
        }
        if ($complete || !$hadresults) {
            return false;
        }
        $url = new \moodle_url('/report/evidencereporter/archives.php');
        $sent = false;
        $locked = [
            [get_string('archivecourse', 'report_evidencereporter'), $name],
        ];
        if ($partial) {
            $locked[] = [get_string('archiveincompletekept', 'report_evidencereporter'), get_string(
                'bulkcounts',
                'report_evidencereporter',
                ['included' => $partial->learners, 'total' => $partial->total]
            )];
        }
        $locked[] = [get_string('emaill_openarchives', 'report_evidencereporter'), $url];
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
     * Ask for a download of the whole archive, made in the background as the given user. Replaces any they had.
     *
     * @param int $archiveid
     * @param int $userid
     * @return bool Queued (false when it's still being made, or already asked for)
     */
    public static function queue_download(int $archiveid, int $userid): bool {
        $archive = self::get($archiveid);
        if (!$archive || $archive->status === self::BUILDING || self::download_pending($archiveid, $userid)) {
            return false;
        }
        get_file_storage()->delete_area_files(
            \context_user::instance($userid)->id,
            'report_evidencereporter',
            self::DOWNLOADAREA,
            $archiveid
        );
        $task = new \report_evidencereporter\task\archive_download();
        $task->set_userid($userid);
        $task->set_custom_data(['archiveid' => $archiveid]);
        \core\task\manager::queue_adhoc_task($task);
        return true;
    }

    /**
     * Is a download of the archive being prepared for the user?
     *
     * @param int $archiveid
     * @param int $userid
     * @return bool
     */
    public static function download_pending(int $archiveid, int $userid): bool {
        foreach (\core\task\manager::get_adhoc_tasks(\report_evidencereporter\task\archive_download::class) as $task) {
            if (
                (int) $task->get_userid() === $userid && $task->get_attempts_available() !== 0
                    && (int) ($task->get_custom_data()->archiveid ?? 0) === $archiveid
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The parts of a download prepared for the user, in order.
     *
     * @param int $archiveid
     * @param int $userid
     * @return \stored_file[]
     */
    public static function download_files(int $archiveid, int $userid): array {
        $files = array_values(get_file_storage()->get_area_files(
            \context_user::instance($userid)->id,
            'report_evidencereporter',
            self::DOWNLOADAREA,
            $archiveid,
            'id',
            false
        ));
        usort($files, fn($a, $b) => strnatcmp($a->get_filename(), $b->get_filename()));
        return $files;
    }

    /**
     * Share an archive's files out into parts no bigger than the limit, in order. A learner's file is never split: one
     * bigger than the limit is a part by itself.
     *
     * @param int[] $sizes file name => bytes
     * @param int $limit
     * @return array File names in each part (at least one part)
     */
    public static function plan_parts(array $sizes, int $limit): array {
        $parts = [[]];
        $total = 0;
        foreach ($sizes as $name => $size) {
            if (end($parts) && $total + $size > $limit) {
                $parts[] = [];
                $total = 0;
            }
            $parts[array_key_last($parts)][] = (string) $name;
            $total += $size;
        }
        return $parts;
    }

    /**
     * Make a download of the whole archive for the current user: every learner's file, in parts, each with the full index
     * and a README, and logged in the export register. Parts already made (before an interruption) are kept.
     *
     * @param int $archiveid
     * @return \stored_file[] The parts
     */
    public static function build_download(int $archiveid): array {
        global $USER;
        $archive = self::get($archiveid);
        if (!$archive) {
            throw new \moodle_exception('invalidrecord', 'error', '', self::TABLE);
        }
        \core_php_time_limit::raise(0);
        raise_memory_limit(MEMORY_HUGE);
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $files = self::files($archiveid);
        $parts = self::plan_parts(array_map(fn($f) => (int) $f->get_filesize(), $files), self::part_size());
        $partof = [];
        foreach ($parts as $i => $names) {
            $partof += array_fill_keys($names, $i + 1);
        }

        $index = [[terms::get('learner'), get_string('idnumber'), $str('bulkstatus'), $str('bulkfile'),
            $str('archivemade'), $str('archivepart')]];
        foreach (self::get_users($archiveid) as $row) {
            $file = $files[$row->filename] ?? null;
            $index[] = [$row->fullname, $row->idnumber, $row->status, $row->filename,
                $file ? dates::datetime((int) $file->get_timecreated()) : '', $partof[$row->filename] ?? ''];
        }
        $csv = '';
        foreach ($index as $line) {
            $csv .= implode(',', array_map(fn($v) => '"' . str_replace('"', '""', (string) $v) . '"', $line)) . "\r\n";
        }

        $contextid = \context_user::instance($USER->id)->id;
        $fs = get_file_storage();
        $base = $str('archive') . ' - ' . $archive->shortname . ' - '
            . userdate((int) $archive->timearchived, '%Y-%m-%d');
        foreach ($parts as $i => $names) {
            $part = count($parts) > 1 ? $str('bulkpart', ['part' => $i + 1, 'parts' => count($parts)]) : '';
            $filename = clean_filename($base . ($part !== '' ? ' - ' . $part : '') . '.zip');
            if ($fs->file_exists($contextid, 'report_evidencereporter', self::DOWNLOADAREA, $archiveid, '/', $filename)) {
                continue;
            }
            $before = self::temp_dirs();
            $topack = ['index.csv' => [$csv], 'README.txt' => [self::readme($archive, $part)]];
            foreach ($names as $name) {
                $topack[$name] = $files[$name];
            }
            $zippath = make_request_directory() . '/archive.zip';
            if (!get_file_packer('application/zip')->archive_to_pathname($topack, $zippath, false)) {
                self::clear_temp($before);
                throw new \moodle_exception('packfailed', 'report_evidencereporter');
            }
            $fs->create_file_from_pathname([
                'contextid' => $contextid,
                'component' => 'report_evidencereporter',
                'filearea' => self::DOWNLOADAREA,
                'itemid' => $archiveid,
                'filepath' => '/',
                'filename' => $filename,
                'userid' => $USER->id,
            ], $zippath);
            exports::log(exports::TYPE_BULK, $zippath, $filename, [
                'description' => implode(' · ', array_filter([$str('archive'), $archive->coursename, $part])),
                'learners' => count($names),
                'manifest' => $csv,
            ]);
            self::clear_temp($before);
        }
        return self::download_files($archiveid, (int) $USER->id);
    }

    /**
     * The README in each part of a download.
     *
     * @param stdClass $archive
     * @param string $part "part 1 of 3", or '' when there's only one
     * @return string
     */
    private static function readme(stdClass $archive, string $part): string {
        global $USER;
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $lines = [
            $str('archive') . ': ' . $archive->coursename . ($part !== '' ? ' (' . $part . ')' : ''),
            str_repeat('=', 40),
            $str('archivecategory') . ': ' . $archive->categoryname,
            $str('archivedates') . ': ' . ($archive->startdate ? dates::date((int) $archive->startdate) : '-') . ' - '
                . ($archive->enddate ? dates::date((int) $archive->enddate) : '-'),
            $str('archivemade') . ': ' . dates::datetime((int) $archive->timearchived, 'strftimedaydatetime')
                . ' (' . $str('archivereason_' . $archive->reason) . ')',
            $str('archivekeepuntil') . ': ' . dates::date((int) $archive->keepuntil),
            $str('generated') . ': ' . dates::datetime(time(), 'strftimedaydatetime') . ' · ' . fullname($USER),
            '',
        ];
        if ($archive->status !== self::COMPLETE) {
            $lines[] = $str('archiveincompletenote');
            $lines[] = '';
        }
        if ((int) $archive->outdated !== 0) {
            $lines[] = $str((int) $archive->outdated === self::GROUPS_MISSING ? 'archivegroupsmissing' : 'archivegroupsunknown');
            $lines[] = '';
        }
        $lines[] = $str('archivereadme');
        if ($part !== '') {
            $lines[] = '';
            $lines[] = $str('archivepartreadme');
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Delete prepared downloads: those past their days, or every one of the given archives.
     *
     * @param int[]|null $archiveids Null for those past their days
     * @return int Files deleted
     */
    public static function delete_downloads(?array $archiveids = null): int {
        global $DB;
        $where = 'component = ? AND filearea = ? AND filename <> ?';
        $params = ['report_evidencereporter', self::DOWNLOADAREA, '.'];
        if ($archiveids === null) {
            $where .= ' AND timecreated < ?';
            $params[] = time() - self::DOWNLOAD_DAYS * DAYSECS;
        } else if ($archiveids) {
            [$in, $inparams] = $DB->get_in_or_equal($archiveids);
            $where .= " AND itemid $in";
            $params = array_merge($params, $inparams);
        } else {
            return 0;
        }
        $fs = get_file_storage();
        $records = $DB->get_records_select('files', $where, $params, '', 'id');
        foreach ($records as $record) {
            $fs->get_file_by_id($record->id)->delete();
        }
        return count($records);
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
        self::delete_downloads([$archiveid]);
        $DB->delete_records(self::USERS, ['archiveid' => $archiveid]);
        $DB->delete_records(self::TABLE, ['id' => $archiveid]);
    }

    /**
     * Remove learners from every archive (privacy requests): their files and their rows, and any downloads prepared from
     * those archives.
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
        $rows = $DB->get_records_select(self::USERS, "userid $in", $params);
        self::delete_downloads(array_values(array_unique(array_map(fn($row) => (int) $row->archiveid, $rows))));
        foreach ($rows as $row) {
            if ($row->filename !== '') {
                $file = $fs->get_file($contextid, 'report_evidencereporter', self::FILEAREA, $row->archiveid, '/', $row->filename);
                $size = 0;
                if ($file) {
                    $size = (int) $file->get_filesize();
                    $file->delete();
                }
                $sql = "UPDATE {" . self::TABLE . "} SET learners = learners - 1, size = size - ?
                         WHERE id = ? AND learners > 0";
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
