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
 * Change history, for "was anything changed after the fact?": every change to a learner's grade and feedback for an
 * assessment (from the gradebook's own history: who, when, from what to what), and the learner's competency evidence
 * log (every rating, override and piece of evidence, which Moodle never edits). Changes made after the unit was signed
 * off are flagged.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class change_history {
    /**
     * Whether the current user may see an assessment's change history for a learner: whoever can see every grade in
     * the course.
     *
     * @param cm_info $cm
     * @return bool
     */
    public static function can_view(cm_info $cm): bool {
        return has_capability('moodle/grade:viewall', \context_course::instance($cm->course));
    }

    /**
     * How long the gradebook keeps its history, or null if forever.
     *
     * @return int|null Days
     */
    public static function history_lifetime(): ?int {
        global $CFG;
        $days = (int) ($CFG->gradehistorylifetime ?? 0);
        return $days > 0 ? $days : null;
    }

    /**
     * Every change to the learner's grade and feedback for an assessment, oldest first.
     *
     * @param int $userid
     * @param cm_info $cm
     * @param identity|null $identity To redact staff names and the learner in feedback
     * @return stdClass[] time, byid, by, action (created, updated, deleted), item (grade item name when the activity has
     *     several), changes (string[]: what changed), gradebefore, gradeafter, feedbackbefore, feedbackafter,
     *     feedbackchanged, aftersignoff
     */
    public static function grade_changes(int $userid, cm_info $cm, ?identity $identity = null): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $items = \grade_item::fetch_all(['itemtype' => 'mod', 'itemmodule' => $cm->modname, 'iteminstance' => $cm->instance,
            'courseid' => $cm->course]) ?: [];
        if (!$items) {
            return [];
        }
        $signedoff = self::signed_off_time($userid, $cm);
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $result = [];
        foreach ($items as $item) {
            $history = $DB->get_records(
                'grade_grades_history',
                ['itemid' => $item->id, 'userid' => $userid],
                'timemodified ASC, id ASC'
            );
            $previous = null;
            foreach ($history as $h) {
                $changes = [];
                $before = $previous;
                $gradebefore = $before ? self::format_grade($item, $before->finalgrade) : '';
                $gradeafter = self::format_grade($item, $h->finalgrade);
                $feedbackbefore = $before ? self::plain((string) $before->feedback) : '';
                $feedbackafter = self::plain((string) $h->feedback);
                $action = match ((int) $h->action) {
                    GRADE_HISTORY_INSERT => 'created',
                    GRADE_HISTORY_DELETE => 'deleted',
                    default => 'updated',
                };
                if ($action === 'created' || $gradebefore !== $gradeafter) {
                    if ($h->finalgrade !== null || $before) {
                        $changes[] = $str('historygrade');
                    }
                }
                if ($feedbackbefore !== $feedbackafter) {
                    $changes[] = $str('historyfeedback');
                }
                foreach (['overridden', 'locked', 'hidden'] as $flag) {
                    if ($before && (bool) $before->$flag !== (bool) $h->$flag) {
                        $changes[] = $str('history' . $flag . ((bool) $h->$flag ? 'on' : 'off'));
                    }
                }
                $previous = $h;
                if (!$changes && $action !== 'deleted') {
                    continue;
                }
                $byid = (int) ($h->loggeduser ?: $h->usermodified);
                $user = $byid ? \core_user::get_user($byid) : null;
                $name = $user ? fullname($user) : '-';
                $result[] = (object) [
                    'time' => (int) $h->timemodified,
                    'byid' => $byid,
                    'by' => $identity ? $identity->person($byid, $name) : $name,
                    'action' => $action,
                    'item' => count($items) > 1 ? $item->get_name() : '',
                    'changes' => $changes,
                    'gradebefore' => $gradebefore,
                    'gradeafter' => $gradeafter,
                    'feedbackbefore' => $identity ? $identity->text($feedbackbefore) : $feedbackbefore,
                    'feedbackafter' => $identity ? $identity->text($feedbackafter) : $feedbackafter,
                    'feedbackchanged' => $feedbackbefore !== $feedbackafter,
                    'aftersignoff' => $signedoff && (int) $h->timemodified > $signedoff,
                ];
            }
        }
        usort($result, fn($a, $b) => $a->time <=> $b->time);
        return $result;
    }

    /**
     * The learner's competency evidence for units (and anything under them), oldest first.
     *
     * @param int $userid
     * @param int[] $competencyids
     * @param identity|null $identity
     * @return stdClass[] time, competency (label), action, description, grade, note, by, byid
     */
    public static function evidence_log(int $userid, array $competencyids, ?identity $identity = null): array {
        global $DB;
        if (!$competencyids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($competencyids, SQL_PARAMS_NAMED, 'elc');
        $records = $DB->get_records_sql(
            "SELECT e.*, c.id AS cid, c.shortname, c.idnumber
               FROM {competency_evidence} e
               JOIN {competency_usercomp} uc ON uc.id = e.usercompetencyid
               JOIN {competency} c ON c.id = uc.competencyid
              WHERE uc.userid = :userid AND uc.competencyid {$insql}
           ORDER BY e.timecreated ASC, e.id ASC",
            ['userid' => $userid] + $params
        );
        $str = fn($k) => get_string($k, 'report_evidencereporter');
        $result = [];
        foreach ($records as $r) {
            $competency = new \core_competency\competency((int) $r->cid);
            $grade = '';
            if ($r->grade !== null) {
                $scale = $competency->get_scale();
                $grade = $scale ? ($scale->get_nearest_item((int) $r->grade) ?: '') : (string) $r->grade;
            }
            try {
                $desca = $r->desca === null ? null : json_decode((string) $r->desca);
                $description = get_string((string) $r->descidentifier, (string) $r->desccomponent, $desca);
            } catch (\Throwable $e) {
                $description = (string) $r->descidentifier;
            }
            $byid = (int) $r->actionuserid;
            $user = $byid ? \core_user::get_user($byid) : null;
            $name = $user ? fullname($user) : '';
            $note = trim(html_to_text((string) $r->note, 0, false));
            $result[] = (object) [
                'time' => (int) $r->timecreated,
                'competency' => scope::unit_label($r),
                'action' => $str('historyaction_' . match ((int) $r->action) {
                    \core_competency\evidence::ACTION_OVERRIDE => 'override',
                    \core_competency\evidence::ACTION_COMPLETE => 'complete',
                    default => 'log',
                }),
                'description' => $identity ? $identity->text($description) : $description,
                'grade' => $grade,
                'note' => $identity ? $identity->text($note) : $note,
                'byid' => $byid,
                'by' => $name === '' ? '' : ($identity ? $identity->person($byid, $name) : $name),
            ];
        }
        return $result;
    }

    /**
     * When the units an assessment assesses were first signed off (rated proficient) for the learner, if they were.
     *
     * @param int $userid
     * @param cm_info $cm
     * @return int|null
     */
    public static function signed_off_time(int $userid, cm_info $cm): ?int {
        global $DB;
        $links = $DB->get_records('competency_modulecomp', ['cmid' => $cm->id], '', 'id, competencyid');
        if (!$links) {
            return null;
        }
        $units = [];
        foreach (marking::get_units((int) $cm->course) as $unit) {
            foreach ($links as $link) {
                $path = (string) $DB->get_field('competency', 'path', ['id' => $link->competencyid]);
                if ((int) $link->competencyid === (int) $unit->id || str_contains($path, '/' . $unit->id . '/')) {
                    $units[(int) $unit->id] = true;
                }
            }
        }
        if (!$units) {
            return null;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($units), SQL_PARAMS_NAMED, 'sou');
        $time = $DB->get_field_sql(
            "SELECT MIN(e.timecreated)
               FROM {competency_evidence} e
               JOIN {competency_usercomp} uc ON uc.id = e.usercompetencyid
               JOIN {competency} c ON c.id = uc.competencyid
              WHERE uc.userid = :userid AND uc.competencyid {$insql} AND e.action = :override AND e.grade IS NOT NULL",
            ['userid' => $userid, 'override' => \core_competency\evidence::ACTION_OVERRIDE] + $params
        );
        return $time ? (int) $time : null;
    }

    /**
     * The units and criteria an assessment assesses, with the units above them.
     *
     * @param cm_info $cm
     * @return int[]
     */
    public static function competency_ids(cm_info $cm): array {
        global $DB;
        $ids = [];
        foreach ($DB->get_fieldset_select('competency_modulecomp', 'competencyid', 'cmid = ?', [$cm->id]) as $id) {
            $ids[(int) $id] = true;
            $path = (string) $DB->get_field('competency', 'path', ['id' => $id]);
            foreach (array_filter(explode('/', $path)) as $ancestor) {
                if ((int) $ancestor) {
                    $ids[(int) $ancestor] = true;
                }
            }
        }
        return array_keys($ids);
    }

    /**
     * The change history of a learner's assessment as HTML, for the page and evidence packs.
     *
     * @param int $userid
     * @param cm_info $cm
     * @param identity|null $identity
     * @param bool $forpdf Spaced for a PDF
     * @param bool $withfeedback Show the feedback given (packs without feedback leave it out)
     * @return string
     */
    public static function html(
        int $userid,
        cm_info $cm,
        ?identity $identity = null,
        bool $forpdf = false,
        bool $withfeedback = true
    ): string {
        $str = fn($k, $a = null) => get_string($k, 'report_evidencereporter', $a);
        $gap = $forpdf ? pdf_style::space(16) : '';
        $out = '';
        $user = \core_user::get_user($userid, '*', MUST_EXIST);
        $learner = $identity ? $identity->person($userid, fullname($user)) : fullname($user);
        $out .= \html_writer::tag('p', $str('historyintro', (object) [
            'learner' => s($learner),
            'activity' => s($cm->get_formatted_name()),
        ]));
        if ($identity) {
            // Who and what this is about, as on every document in a pack.
            $details = new \html_table();
            $details->attributes['class'] = 'table table-sm er-details';
            $rows = $identity->rows() + [
                get_string('course') => format_string(get_course($cm->course)->fullname),
                $str('activity') => $cm->get_formatted_name(),
            ];
            foreach ($rows as $label => $value) {
                $details->data[] = [\html_writer::tag('strong', s($label)), s($value)];
            }
            $out .= \html_writer::table($details);
        }
        $signedoff = self::signed_off_time($userid, $cm);
        if ($signedoff) {
            $out .= \html_writer::tag('p', $str('historysignedoff', dates::datetime($signedoff)));
        }
        if ($days = self::history_lifetime()) {
            $out .= \html_writer::div($str('historylifetime', $days), 'alert alert-warning');
        }

        // Grade and feedback.
        $out .= $gap . \html_writer::tag('h3', $str('historygradeheading'));
        $changes = self::grade_changes($userid, $cm, $identity);
        if (!$changes) {
            $out .= \html_writer::tag('p', $str('historynogradechanges'));
        } else {
            $late = count(array_filter($changes, fn($c) => $c->aftersignoff));
            if ($late) {
                $out .= \html_writer::div($str('historyaftersignoffcount', $late), 'alert alert-warning');
            }
            $table = new \html_table();
            $table->attributes['class'] = 'table table-sm table-bordered er-history';
            $table->head = [$str('historywhen'), $str('historyby'), $str('historywhat'), $str('activitygrade')];
            if ($withfeedback) {
                $table->head[] = $str('feedback');
            }
            if ($forpdf) {
                $table->size = $withfeedback ? ['16%', '16%', '18%', '14%', '36%'] : ['22%', '22%', '34%', '22%'];
            }
            foreach ($changes as $c) {
                $what = s(implode(', ', $c->changes));
                if ($c->item !== '') {
                    $what = s($c->item) . ': ' . $what;
                }
                if ($c->action === 'deleted') {
                    $what .= ($what ? '<br>' : '') . $str('historydeleted');
                }
                if ($c->aftersignoff) {
                    $what .= '<br>' . \html_writer::span($str('historyaftersignoff'), 'badge bg-warning text-dark');
                }
                $grade = $c->gradebefore !== '' && $c->gradebefore !== $c->gradeafter
                    ? s($c->gradebefore) . ' &rarr; ' . s($c->gradeafter) : s($c->gradeafter);
                $feedback = '';
                if ($c->feedbackchanged) {
                    $feedback = ($c->feedbackbefore !== '' ? \html_writer::div(
                        \html_writer::tag('strong', $str('historybefore')) . ' ' . s($c->feedbackbefore),
                        'small text-muted'
                    ) : '') . \html_writer::div(\html_writer::tag('strong', $str('historyafter')) . ' '
                        . ($c->feedbackafter !== '' ? s($c->feedbackafter) : '-'));
                }
                $cells = [dates::datetime($c->time), s($c->by), $what, $grade];
                if ($withfeedback) {
                    $cells[] = $feedback;
                }
                $row = new \html_table_row($cells);
                if ($c->aftersignoff) {
                    $row->attributes['class'] = 'table-warning';
                }
                $table->data[] = $row;
            }
            $out .= \html_writer::table($table);
        }

        // Competency evidence.
        $out .= $gap . \html_writer::tag('h3', $str('historyevidenceheading'));
        $log = self::evidence_log($userid, self::competency_ids($cm), $identity);
        if (!$log) {
            $out .= \html_writer::tag('p', $str('historynoevidence'));
        } else {
            $out .= \html_writer::tag('p', $str('historyevidenceintro'), ['class' => 'small text-muted']);
            $table = new \html_table();
            $table->attributes['class'] = 'table table-sm table-bordered er-history';
            $table->head = [$str('historywhen'), $str('historyunit'), $str('historyaction'), $str('historyrating'),
                $str('historyby'), $str('historydetail')];
            if ($forpdf) {
                $table->size = ['15%', '20%', '12%', '13%', '15%', '25%'];
            }
            foreach ($log as $e) {
                $detail = s($e->description) . ($e->note !== '' ? '<br>' . \html_writer::span(s($e->note), 'small') : '');
                $table->data[] = [dates::datetime($e->time), s($e->competency), s($e->action), s($e->grade),
                    s($e->by), $detail];
            }
            $out .= \html_writer::table($table);
        }
        $out .= $gap . \html_writer::tag('p', $str('historyfooter'), ['class' => 'small text-muted']);
        return $out;
    }

    /**
     * A grade as the gradebook would show it.
     *
     * @param \grade_item $item
     * @param mixed $value
     * @return string
     */
    private static function format_grade(\grade_item $item, $value): string {
        if ($value === null) {
            return '-';
        }
        return grade_format_gradevalue((float) $value, $item, true);
    }

    /**
     * Feedback as plain text.
     *
     * @param string $html
     * @return string
     */
    private static function plain(string $html): string {
        return trim(preg_replace('/\s+/', ' ', html_to_text($html, 0, false)));
    }
}
