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

use moodle_url;
use stdClass;

/**
 * Compliance dashboard: everything for a qualification (a course category) in one place, a unit at a time or a learner at
 * a time. Each unit gets a red, amber or green light from what the suite already knows: pre-use reviews of its tools,
 * mapping gaps, when it was last validated and is next due, assessors' credentials, open improvement actions, and its
 * learners' results. A unit's audit pack pulls the records together in one download; its learners' evidence packs go
 * through bulk downloads.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class compliance {
    /** @var string Something needs fixing before an audit. */
    public const RED = 'red';
    /** @var string Something to keep an eye on. */
    public const AMBER = 'amber';
    /** @var string Nothing found. */
    public const GREEN = 'green';

    /** @var string[] Learner statuses for a unit, in the order shown. */
    public const LEARNER_STATUSES = ['competent', 'notyetcompetent', 'inprogress', 'notstarted'];

    /**
     * Every unit delivered in a category, with its light and what's behind it.
     *
     * @param int $categoryid
     * @param int|null $now
     * @return stdClass[] unitid => schedule row (see {@see validation_schedule::build()}) plus courseids, cms (cm_info[]),
     *     gaps, learners (userid => course ids), competent, assessors (userid => credential status or null),
     *     credentialissues, improvements (open items), overdueactions, level, reasons (string[])
     */
    public static function units(int $categoryid, ?int $now = null): array {
        global $DB;
        $now = $now ?? time();
        $rows = validation_schedule::sort(validation_schedule::build($categoryid, $now));
        $improvements = array_filter(improvements::get_all($now), fn($i) => $i->status === 'open');
        foreach ($rows as $unitid => $row) {
            $row->courseids = $row->unit->courseids;
            $row->cms = [];
            $row->gaps = 0;
            $row->learners = [];
            $row->assessors = [];
            foreach ($row->courseids as $courseid) {
                foreach (marking::get_assessments($courseid, [$unitid]) as $cmid => $assessment) {
                    $row->cms[(int) $cmid] = $assessment->cm;
                }
                $row->gaps += (int) mapping_matrix::build($courseid, $unitid)->gaps;
                foreach (array_keys(marking::get_learners($courseid)) as $userid) {
                    $row->learners[(int) $userid][] = $courseid;
                }
                $context = \context_course::instance($courseid);
                foreach (get_enrolled_users($context, 'report/evidencereporter:marking', 0, 'u.id') as $user) {
                    $row->assessors[(int) $user->id] = credentials::status((int) $user->id, $now);
                }
            }
            $row->competent = self::count_competent($unitid, $row->courseids, array_keys($row->learners));
            $row->credentialissues = count(array_filter(
                $row->assessors,
                fn($s) => in_array($s, [credentials::LAPSED, credentials::MISSING], true)
            ));
            $row->improvements = self::unit_improvements($improvements, $unitid, $row->courseids, array_keys($row->cms));
            $row->overdueactions = count(array_filter($row->improvements, fn($i) => $i->overdue));
            $row->appeals = appeals::for_unit((int) $unitid, $row->courseids, array_keys($row->cms));
            $row->appealcounts = appeals::counts($row->appeals, $now);
            [$row->level, $row->reasons] = self::level($row);
        }
        return $rows;
    }

    /**
     * Red, amber or green, and why.
     *
     * @param stdClass $row
     * @return array [level, reasons string[]]
     */
    public static function level(stdClass $row): array {
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $red = [];
        $amber = [];
        if ($row->toolsnotreviewed) {
            $red[] = $str('cmreason_notreviewed', $row->toolsnotreviewed);
        }
        if ($row->gaps) {
            $red[] = $str('cmreason_gaps', $row->gaps);
        }
        if ($row->status === 'overdue') {
            $red[] = $str('cmreason_overdue');
        } else if ($row->status === 'duesoon') {
            $amber[] = $str('cmreason_duesoon');
        } else if ($row->status === 'never') {
            $amber[] = $str('cmreason_never');
        }
        if ($row->credentialissues) {
            $red[] = $str('cmreason_credentials', $row->credentialissues);
        }
        if ($row->overdueactions) {
            $red[] = $str('cmreason_overdueactions', $row->overdueactions);
        } else if ($row->improvements) {
            $amber[] = $str('cmreason_openactions', count($row->improvements));
        }
        if ($row->toolschanged) {
            $amber[] = $str('cmreason_changed', $row->toolschanged);
        }
        if (!empty($row->appealcounts->overdue)) {
            $red[] = $str('cmreason_appealsoverdue', $row->appealcounts->overdue);
        } else if (!empty($row->appealcounts->open)) {
            $amber[] = $str('cmreason_appealsopen', $row->appealcounts->open);
        }
        if (!$row->tools) {
            $red[] = $str('cmreason_notools');
        }
        $level = $red ? self::RED : ($amber ? self::AMBER : self::GREEN);
        return [$level, array_merge($red, $amber)];
    }

    /**
     * Totals for the tiles at the top of the dashboard.
     *
     * @param stdClass[] $rows From {@see units()}
     * @return stdClass units, red, amber, green, notreviewed, gaps, overdue (validations overdue or never done),
     *     credentialissues (assessors), openactions, overdueactions, learners, competent
     */
    public static function totals(array $rows): stdClass {
        $totals = (object) ['units' => count($rows), 'red' => 0, 'amber' => 0, 'green' => 0, 'notreviewed' => 0, 'gaps' => 0,
            'overdue' => 0, 'credentialissues' => 0, 'openactions' => 0, 'overdueactions' => 0, 'learners' => 0,
            'competent' => 0];
        $assessors = [];
        $actions = [];
        $learners = [];
        foreach ($rows as $row) {
            $totals->{$row->level}++;
            $totals->notreviewed += $row->toolsnotreviewed;
            $totals->gaps += $row->gaps;
            $totals->overdue += in_array($row->status, ['overdue', 'never'], true) ? 1 : 0;
            $totals->competent += $row->competent;
            foreach ($row->assessors as $userid => $status) {
                $assessors[$userid] = $status;
            }
            foreach ($row->improvements as $item) {
                $actions[$item->key] = $item;
            }
            $learners += array_flip(array_keys($row->learners));
        }
        $totals->credentialissues = count(array_filter(
            $assessors,
            fn($s) => in_array($s, [credentials::LAPSED, credentials::MISSING], true)
        ));
        $totals->openactions = count($actions);
        $totals->overdueactions = count(array_filter($actions, fn($i) => $i->overdue));
        $totals->learners = count($learners);
        return $totals;
    }

    /**
     * How many of the learners have the unit rated Competent in one of its courses.
     *
     * @param int $unitid
     * @param int[] $courseids
     * @param int[] $userids
     * @return int
     */
    private static function count_competent(int $unitid, array $courseids, array $userids): int {
        global $DB;
        if (!$courseids || !$userids) {
            return 0;
        }
        [$csql, $cparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cc');
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'cu');
        return (int) $DB->count_records_sql(
            "SELECT COUNT(DISTINCT userid)
               FROM {competency_usercompcourse}
              WHERE competencyid = :unitid AND proficiency = 1 AND courseid {$csql} AND userid {$usql}",
            $cparams + $uparams + ['unitid' => $unitid]
        );
    }

    /**
     * Open improvement actions about a unit: raised on its courses or tools, or found in its validations and
     * pre-use reviews.
     *
     * @param stdClass[] $items From {@see improvements::get_all()}
     * @param int $unitid
     * @param int[] $courseids
     * @param int[] $cmids
     * @return stdClass[]
     */
    private static function unit_improvements(array $items, int $unitid, array $courseids, array $cmids): array {
        $validationids = array_keys(self::validations($unitid, $cmids));
        return array_values(array_filter($items, function ($item) use ($courseids, $cmids, $validationids) {
            if ($item->validationid) {
                return in_array($item->validationid, $validationids, true);
            }
            if ($item->cmid) {
                return in_array($item->cmid, $cmids, true);
            }
            return $item->courseid && in_array($item->courseid, $courseids, true);
        }));
    }

    /**
     * The unit's validations (samples that include it) and pre-use reviews (of its tools), newest first.
     *
     * @param int $unitid
     * @param int[] $cmids
     * @return stdClass[] id => validation record
     */
    public static function validations(int $unitid, array $cmids): array {
        global $DB;
        $ids = $DB->get_fieldset_sql(
            "SELECT DISTINCT v.id
               FROM {" . validation::TABLE . "} v
               JOIN {" . sampling::ITEMS . "} si ON si.sampleid = v.sampleid AND si.removed = 0
              WHERE v.type = :post AND si.competencyid = :unitid",
            ['post' => validation::TYPE_POST, 'unitid' => $unitid]
        );
        if ($cmids) {
            [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
            $ids = array_merge($ids, $DB->get_fieldset_select(
                validation::TABLE,
                'id',
                "type = :pre AND cmid {$insql}",
                $params + ['pre' => validation::TYPE_PRE]
            ));
        }
        // Reviews carried by copies restored at rollover.
        foreach ($cmids as $cmid) {
            $review = validation::latest_preuse((int) $cmid);
            if ($review && !empty($review->carriedfor)) {
                $ids[] = (int) $review->id;
            }
        }
        if (!$ids) {
            return [];
        }
        $records = $DB->get_records_list(validation::TABLE, 'id', array_unique($ids));
        uasort($records, fn($a, $b) => [(int) $b->timefinalised, (int) $b->id] <=> [(int) $a->timefinalised, (int) $a->id]);
        return $records;
    }

    /**
     * Each learner's status in the unit: Competent or Not yet competent when rated in one of its courses; otherwise in
     * progress when any of its assessments has a grade or submission, else not started.
     *
     * @param stdClass $row From {@see units()}
     * @return stdClass[] userid => user, status, courseids
     */
    public static function learner_statuses(stdClass $row): array {
        global $DB;
        $userids = array_keys($row->learners);
        if (!$userids) {
            return [];
        }
        $unitid = (int) $row->unit->id;
        [$csql, $cparams] = $DB->get_in_or_equal($row->courseids, SQL_PARAMS_NAMED, 'lc');
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'lu');
        $rated = [];
        foreach (
            $DB->get_records_select(
                'competency_usercompcourse',
                "competencyid = :unitid AND grade IS NOT NULL AND courseid {$csql} AND userid {$usql}",
                $cparams + $uparams + ['unitid' => $unitid],
                '',
                'id, userid, proficiency'
            ) as $r
        ) {
            $rated[(int) $r->userid] = max($rated[(int) $r->userid] ?? 0, (int) $r->proficiency);
        }
        $started = [];
        if ($row->cms) {
            $items = [];
            foreach ($row->cms as $cm) {
                $items[] = ['m' => $cm->modname, 'i' => (int) $cm->instance, 'c' => (int) $cm->course];
            }
            foreach ($items as $n => $item) {
                $itemid = $DB->get_field('grade_items', 'id', ['itemtype' => 'mod', 'itemmodule' => $item['m'],
                    'iteminstance' => $item['i'], 'courseid' => $item['c'], 'itemnumber' => 0]);
                if (!$itemid) {
                    continue;
                }
                foreach (
                    $DB->get_fieldset_select(
                        'grade_grades',
                        'userid',
                        "itemid = :itemid AND userid {$usql} AND (finalgrade IS NOT NULL OR timemodified > 0)",
                        $uparams + ['itemid' => $itemid]
                    ) as $userid
                ) {
                    $started[(int) $userid] = true;
                }
            }
        }
        $users = $DB->get_records_list('user', 'id', $userids);
        $result = [];
        foreach ($row->learners as $userid => $courseids) {
            if (!isset($users[$userid])) {
                continue;
            }
            $status = isset($rated[$userid]) ? ($rated[$userid] ? 'competent' : 'notyetcompetent')
                : (!empty($started[$userid]) ? 'inprogress' : 'notstarted');
            $result[$userid] = (object) ['user' => $users[$userid], 'status' => $status, 'courseids' => $courseids];
        }
        uasort($result, fn($a, $b) => [$a->user->lastname, $a->user->firstname] <=> [$b->user->lastname, $b->user->firstname]);
        return $result;
    }

    /**
     * The learners in a category's courses that deliver units, by name, optionally filtered by name or email.
     *
     * @param int $categoryid
     * @param string $search
     * @return stdClass[] userid => user
     */
    public static function find_learners(int $categoryid, string $search = ''): array {
        $result = [];
        foreach (validation_schedule::get_units($categoryid) as $unit) {
            foreach ($unit->courseids as $courseid) {
                $result += marking::get_learners($courseid);
            }
        }
        global $DB;
        // Full records, for searching by email and ID number.
        $result = $result ? $DB->get_records_list('user', 'id', array_keys($result)) : [];
        $search = \core_text::strtolower(trim($search));
        if ($search !== '') {
            $result = array_filter($result, fn($u) => str_contains(
                \core_text::strtolower(fullname($u) . ' ' . $u->email . ' ' . $u->idnumber),
                $search
            ));
        }
        uasort($result, fn($a, $b) => [$a->lastname, $a->firstname] <=> [$b->lastname, $b->firstname]);
        return $result;
    }

    /**
     * Build a unit's audit pack: an index, the unit's records and its learners' results, in one ZIP. Learners'
     * evidence packs aren't in it (see {@see queue_learner_packs()}).
     *
     * @param int $categoryid
     * @param int $unitid
     * @param bool $redact Hide learner names (in results and validation reports; supporting documents of validations
     *     are then left out, as they can't be redacted)
     * @return array [zip path, filename, files (count)]
     */
    public static function build_unit_pack(int $categoryid, int $unitid, bool $redact): array {
        global $USER;
        \core_php_time_limit::raise(0);
        raise_memory_limit(MEMORY_HUGE);
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $rows = self::units($categoryid);
        if (!isset($rows[$unitid])) {
            throw new \moodle_exception('invalidrecord', 'error', '', 'competency');
        }
        $row = $rows[$unitid];
        $label = $row->unit->label;
        $files = [];
        $listed = [];
        $add = function (string $folder, string $name, string $content, string $what) use (&$files, &$listed) {
            $path = ($folder !== '' ? clean_filename($folder) . '/' : '') . clean_filename($name);
            $base = $path;
            $n = 2;
            while (isset($files[$path])) {
                $path = preg_replace('/(\.[a-z0-9]+)$/i', ' (' . $n++ . ')$1', $base);
            }
            $files[$path] = [$content];
            $listed[] = [$path, $what];
        };
        $csv = function (array $lines): string {
            $out = '';
            foreach ($lines as $line) {
                $out .= implode(',', array_map(fn($v) => '"' . str_replace('"', '""', (string) $v) . '"', $line)) . "\r\n";
            }
            return "\xEF\xBB\xBF" . $out;
        };

        // Mapping matrix, per course.
        foreach ($row->courseids as $courseid) {
            $course = get_course($courseid);
            $matrix = mapping_matrix::build($courseid, $unitid);
            $add(
                $str('cmfolder_mapping'),
                format_string($course->shortname) . ' - ' . $label . '.pdf',
                mapping_matrix::pdf($matrix, format_string($course->fullname)),
                $str('cmfile_mapping')
            );
        }
        // Assessment tools: the blank assessor guide.
        foreach ($row->cms as $cm) {
            if (!assessor_guide::supports($cm->modname)) {
                continue;
            }
            try {
                $guide = new assessor_guide($cm);
                $add($str('cmfolder_tools'), $guide->get_filename(), $guide->build_pdf(), $str('cmfile_tool'));
            } catch (\Throwable $e) {
                debugging('Evidence Reporter: an assessor guide could not be built: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        // Pre-use reviews and validations, with their supporting documents.
        foreach (self::validations($unitid, array_keys($row->cms)) as $v) {
            $pre = $v->type === validation::TYPE_PRE;
            $folder = $str($pre ? 'cmfolder_preuse' : 'cmfolder_validations');
            $report = new validation_report($v, $pre ? false : $redact);
            try {
                $pdf = $report->build_pdf();
            } catch (\Throwable $e) {
                debugging('Evidence Reporter: a validation report could not be built: ' . $e->getMessage(), DEBUG_DEVELOPER);
                continue;
            }
            $add($folder, $report->get_filename(), $pdf, $str($pre ? 'cmfile_preuse' : 'cmfile_validation'));
            if ($pre || !$redact) {
                $docfolder = $folder . '/' . validation_documents::folder_for($report->get_filename());
                foreach (validation_documents::get((int) $v->id) as $doc) {
                    $add($docfolder, $doc->get_filename(), $doc->get_content(), $str('cmfile_document'));
                }
            }
        }
        // Validation schedule line.
        $add('', $str('cmfile_schedulename') . '.csv', $csv([
            [$str('scheduleunit'), get_string('courses'), $str('schedulelast'), $str('scheduledisagree'),
                $str('scheduletools'), $str('schedulenotreviewed'), $str('schedulerisk'), $str('scheduledue'),
                $str('schedulestatus')],
            [$label, implode(', ', $row->courses), $row->lastvalidated ? dates::date($row->lastvalidated) : '',
                $row->disagreements, $row->tools, $row->toolsnotreviewed,
                $row->risk ? $str('schedulerisk_' . $row->risk) : $str('schedulenotrated'),
                $row->due ? dates::date($row->due) : '', $str('schedulestatus_' . $row->status)],
        ]), $str('cmfile_schedule'));
        // Assessors and their credentials.
        $lines = [[get_string('fullnameuser'), get_string('email'), $str('cmcredentials'), $str('cmcredentialstatus')]];
        foreach ($row->assessors as $userid => $status) {
            $user = \core_user::get_user($userid);
            if (!$user || $user->deleted) {
                continue;
            }
            $lines[] = [fullname($user), $user->email, credentials::plain($userid, time()),
                $status ? $str('cmcredstatus_' . $status) : $str('cmcredstatus_none')];
        }
        $add('', $str('cmfile_assessorsname') . '.csv', $csv($lines), $str('cmfile_assessors'));
        // Improvement actions about the unit (open and closed).
        $all = self::unit_improvements(improvements::get_all(), $unitid, $row->courseids, array_keys($row->cms));
        $lines = [[$str('cisource'), $str('cifinding'), $str('cmaction'), $str('cmdue'), get_string('status')]];
        foreach ($all as $item) {
            $lines[] = [$item->sourcelabel, $item->finding, $item->action, $item->duedate ? dates::date($item->duedate) : '',
                $item->overdue ? $str('cmoverdue') : $str('cmstatus_' . $item->status)];
        }
        $add('', $str('cmfile_improvementsname') . '.csv', $csv($lines), $str('cmfile_improvements'));
        // Appeals about the unit.
        $lines = [[$str('appeallodged'), get_string('fullnameuser'), $str('appealsubject'), $str('appealdecision'),
            get_string('status'), $str('appealdue'), $str('appealdecided'), $str('appealdaystaken')]];
        $n = 0;
        foreach ($row->appeals as $appeal) {
            $n++;
            $learner = \core_user::get_user($appeal->userid);
            $name = $redact ? $str('cmlearnern', $n) : ($learner ? fullname($learner) : '');
            $lines[] = [dates::date((int) $appeal->timelodged), $name,
                appeals::subject($appeal), (string) $appeal->decision, appeals::status_text($appeal),
                dates::date((int) $appeal->duedate), $appeal->timedecided ? dates::date((int) $appeal->timedecided) : '',
                (string) appeals::days_taken($appeal)];
        }
        $add('', $str('cmfile_appealsname') . '.csv', $csv($lines), $str('cmfile_appeals'));
        // Learners' results.
        $lines = [[get_string('fullnameuser'), get_string('idnumber'), get_string('courses'), get_string('status')]];
        $n = 0;
        foreach (self::learner_statuses($row) as $learner) {
            $n++;
            $lines[] = [$redact ? $str('cmlearnern', $n) : fullname($learner->user), $redact ? '' : $learner->user->idnumber,
                implode(', ', array_map(fn($id) => format_string(get_course($id)->shortname), $learner->courseids)),
                $str('cmls_' . $learner->status)];
        }
        $add('', $str('cmfile_learnersname') . '.csv', $csv($lines), $str('cmfile_learners'));

        // The index: the unit's checks and every file.
        $checks = '';
        foreach (self::checks($row) as $check) {
            $checks .= '<tr><td>' . s($check['label']) . '</td><td>' . s($check['value']) . '</td><td class="' . $check['level']
                . '">' . s($str('cmlevel_' . $check['level'])) . '</td></tr>';
        }
        $list = '';
        foreach ($listed as [$path, $what]) {
            $list .= '<tr><td><a href="' . s(str_replace(' ', '%20', $path)) . '">' . s($path) . '</a></td><td>' . s($what)
                . '</td></tr>';
        }
        $title = $str('cmpacktitle', $label);
        $index = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . s($title) . '</title><style>'
            . 'body{font-family:Arial,sans-serif;margin:2em;max-width:60em}table{border-collapse:collapse;width:100%;'
            . 'margin-bottom:2em}td,th{border:1px solid #ccc;padding:.4em;text-align:left}.red{background:#f8d7da}'
            . '.amber{background:#fff3cd}.green{background:#d1e7dd}</style></head><body><h1>' . s($title) . '</h1><p>'
            . s($str('cmpackmade', (object) ['who' => fullname($USER), 'when' => dates::datetime(time())])) . '</p><p>'
            . s(implode(', ', $row->courses)) . '</p><h2>' . s($str('cmchecks')) . '</h2><table><tr><th>'
            . s($str('cmcheck')) . '</th><th>' . s($str('cmfinding')) . '</th><th>' . s($str('cmlevel')) . '</th></tr>'
            . $checks . '</table><h2>' . s($str('cmfiles')) . '</h2><table><tr><th>' . s($str('cmfile')) . '</th><th>'
            . s($str('cmwhat')) . '</th></tr>' . $list . '</table><p>' . s($str('cmpacklearnersnote')) . '</p></body></html>';
        $files = ['index.html' => [$index]] + $files;

        $filename = clean_filename($title . ' ' . date('Y-m-d') . '.zip');
        $zippath = make_request_directory() . '/' . $filename;
        (new \zip_packer())->archive_to_pathname($files, $zippath);
        exports::log(exports::TYPE_UNIT, $zippath, $filename, ['description' => $title,
            'learners' => count($row->learners), 'redactname' => $redact, 'manifest' => $index]);
        return [$zippath, $filename, count($files)];
    }

    /**
     * The checks shown for a unit, on its page and in its audit pack.
     *
     * @param stdClass $row From {@see units()}
     * @return array[] label, value, level
     */
    public static function checks(stdClass $row): array {
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $checks = [];
        $checks[] = ['label' => $str('cmcheck_tools'), 'value' => $str('cmvalue_tools', (object) ['tools' => $row->tools,
            'notreviewed' => $row->toolsnotreviewed, 'changed' => $row->toolschanged]),
            'level' => !$row->tools || $row->toolsnotreviewed ? self::RED : ($row->toolschanged ? self::AMBER : self::GREEN)];
        $checks[] = ['label' => $str('cmcheck_mapping'), 'value' => $row->gaps ? $str('cmreason_gaps', $row->gaps)
            : $str('cmvalue_nogaps'), 'level' => $row->gaps ? self::RED : self::GREEN];
        $checks[] = ['label' => $str('cmcheck_validation'), 'value' => $str('schedulestatus_' . $row->status)
            . ($row->lastvalidated ? ' · ' . $str('cmvalue_last', dates::date($row->lastvalidated)) : '')
            . ($row->due ? ' · ' . $str('cmvalue_due', dates::date($row->due)) : ''),
            'level' => $row->status === 'overdue' ? self::RED : ($row->status === 'ok' ? self::GREEN : self::AMBER)];
        $credentialed = array_filter($row->assessors, fn($s) => $s !== null);
        $checks[] = ['label' => $str('cmcheck_credentials'), 'value' => $credentialed
            ? $str('cmvalue_credentials', (object) ['assessors' => count($row->assessors), 'issues' => $row->credentialissues])
            : $str('cmvalue_nocredentials', count($row->assessors)),
            'level' => $row->credentialissues ? self::RED : ($credentialed ? self::GREEN : self::AMBER)];
        $checks[] = ['label' => $str('cmcheck_improvements'), 'value' => $str('cmvalue_improvements', (object) [
            'open' => count($row->improvements), 'overdue' => $row->overdueactions]),
            'level' => $row->overdueactions ? self::RED : ($row->improvements ? self::AMBER : self::GREEN)];
        $counts = $row->appealcounts ?? (object) ['total' => 0, 'open' => 0, 'overdue' => 0];
        $checks[] = ['label' => $str('cmcheck_appeals'), 'value' => $str('cmvalue_appeals', $counts),
            'level' => $counts->overdue ? self::RED : ($counts->open ? self::AMBER : self::GREEN)];
        $checks[] = ['label' => $str('cmcheck_learners'), 'value' => $str('cmvalue_learners', (object) [
            'learners' => count($row->learners), 'competent' => $row->competent]), 'level' => self::GREEN];
        return $checks;
    }

    /**
     * Queue evidence packs for a unit's learners, as a bulk download (one part per 200 learners). They appear on the
     * bulk downloads page when ready.
     *
     * @param int $categoryid
     * @param int $unitid
     * @param int[] $userids
     * @param bool $includefeedback
     * @param bool $redact Hide learner names and usernames
     * @return int Parts queued
     */
    public static function queue_learner_packs(
        int $categoryid,
        int $unitid,
        array $userids,
        bool $includefeedback,
        bool $redact
    ): int {
        global $USER;
        $userids = array_values(array_map('intval', $userids));
        $chunks = $userids ? array_chunk($userids, bulk::MAX_LEARNERS) : [];
        $requested = time();
        foreach ($chunks as $i => $chunk) {
            $task = new \report_evidencereporter\task\bulk_download();
            $task->set_userid((int) $USER->id);
            $task->set_custom_data([
                'sourcetype' => 'category',
                'sourceid' => $categoryid,
                'subcategories' => true,
                'frameworkid' => 0,
                'competencyid' => $unitid,
                'mode' => bulk::MODE_PACKS,
                'includefeedback' => $includefeedback,
                'redactname' => $redact,
                'redactusername' => $redact,
                'redactstaff' => false,
                'groupfilter' => '',
                'userids' => $chunk,
                'part' => $i + 1,
                'parts' => count($chunks),
                'first' => $i * bulk::MAX_LEARNERS + 1,
                'total' => count($userids),
                'requested' => $requested,
            ]);
            \core\task\manager::queue_adhoc_task($task);
        }
        return count($chunks);
    }
}
