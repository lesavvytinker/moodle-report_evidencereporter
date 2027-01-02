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

namespace report_evidencereporter\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\provider as metadata_provider;
use core_privacy\local\request\core_userlist_provider;
use core_privacy\local\request\plugin\provider as plugin_provider;
use core_privacy\local\request\user_preference_provider;
use core_privacy\local\request\{approved_contextlist, approved_userlist, contextlist, userlist, writer};
use report_evidencereporter\local\bulk;
use report_evidencereporter\local\reasonable_adjustments;
use report_evidencereporter\local\attempt_snapshots;
use report_evidencereporter\local\declaration_defaults;
use report_evidencereporter\local\declarations;
use report_evidencereporter\local\observations;
use report_evidencereporter\local\appeals;
use report_evidencereporter\local\archives;
use report_evidencereporter\local\placements;
use report_evidencereporter\local\release_hold;
use report_evidencereporter\local\sampling;
use report_evidencereporter\local\status_log;
use report_evidencereporter\local\validation;

/**
 * Privacy provider.
 *
 * The plugin stores bulk evidence downloads (ZIP files kept in the requesting user's own file area for
 * {@see bulk::KEEP_DAYS} days) and validation samples (in the system context): which learners' judgements were drawn,
 * who drew them, who assessed them and who swapped them out; and reasonable adjustments made for learners (in each
 * activity's context): what, why, who approved and who recorded them. Everything else it shows comes from the competency
 * and gradebook subsystems.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements core_userlist_provider, metadata_provider, plugin_provider, user_preference_provider {
    /**
     * Describe stored data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:bulkfiles');
        $collection->add_database_table(sampling::TABLE, [
            'name' => 'privacy:metadata:samp:name',
            'filters' => 'privacy:metadata:samp:filters',
            'createdby' => 'privacy:metadata:samp:createdby',
            'timecreated' => 'privacy:metadata:samp:timecreated',
        ], 'privacy:metadata:samp');
        $collection->add_database_table(sampling::ITEMS, [
            'userid' => 'privacy:metadata:sitem:userid',
            'competencyid' => 'privacy:metadata:sitem:competencyid',
            'assessorid' => 'privacy:metadata:sitem:assessorid',
            'result' => 'privacy:metadata:sitem:result',
            'mark' => 'privacy:metadata:sitem:mark',
            'removedreason' => 'privacy:metadata:sitem:removedreason',
            'removedby' => 'privacy:metadata:sitem:removedby',
        ], 'privacy:metadata:sitem');
        $collection->add_database_table(status_log::TABLE, [
            'userid' => 'privacy:metadata:ustat:userid',
            'status' => 'privacy:metadata:ustat:status',
            'activitydate' => 'privacy:metadata:ustat:activitydate',
        ], 'privacy:metadata:ustat');
        $collection->add_database_table(validation::TABLE, [
            'createdby' => 'privacy:metadata:val:createdby',
            'finalisedby' => 'privacy:metadata:val:finalisedby',
        ], 'privacy:metadata:val');
        $collection->add_database_table(validation::VALIDATORS, [
            'userid' => 'privacy:metadata:valr:userid',
            'name' => 'privacy:metadata:valr:name',
            'credentials' => 'privacy:metadata:valr:credentials',
            'declared' => 'privacy:metadata:valr:declared',
            'confirmed' => 'privacy:metadata:valr:confirmed',
            'timeconfirmed' => 'privacy:metadata:valr:timeconfirmed',
            'confirmedby' => 'privacy:metadata:valr:confirmedby',
            'confirmnote' => 'privacy:metadata:valr:confirmnote',
        ], 'privacy:metadata:valr');
        $collection->add_database_table(validation::JUDGEMENTS, [
            'userid' => 'privacy:metadata:valj:userid',
            'notes' => 'privacy:metadata:valj:notes',
        ], 'privacy:metadata:valj');
        $collection->add_database_table(\report_evidencereporter\local\validation_schedule::TABLE, [
            'userid' => 'privacy:metadata:vrisk:userid',
            'notes' => 'privacy:metadata:vrisk:notes',
        ], 'privacy:metadata:vrisk');
        $collection->add_database_table(\report_evidencereporter\local\improvements::TABLE, [
            'ownerid' => 'privacy:metadata:ci:ownerid',
            'createdby' => 'privacy:metadata:ci:createdby',
            'closedby' => 'privacy:metadata:ci:closedby',
            'reviewedby' => 'privacy:metadata:ci:reviewedby',
        ], 'privacy:metadata:ci');
        $collection->add_database_table(\report_evidencereporter\local\exports::TABLE, [
            'userid' => 'privacy:metadata:exp:userid',
            'learnerid' => 'privacy:metadata:exp:learnerid',
            'filename' => 'privacy:metadata:exp:filename',
            'sentto' => 'privacy:metadata:exp:sentto',
            'notedby' => 'privacy:metadata:exp:notedby',
            'timecreated' => 'privacy:metadata:exp:timecreated',
        ], 'privacy:metadata:exp');
        $collection->add_database_table(\report_evidencereporter\local\reconciliation::TABLE, [
            'userid' => 'privacy:metadata:rec:userid',
            'filename' => 'privacy:metadata:rec:filename',
            'timecreated' => 'privacy:metadata:rec:timecreated',
        ], 'privacy:metadata:rec');
        $collection->add_database_table(\report_evidencereporter\local\credit_transfer::TABLE, [
            'userid' => 'privacy:metadata:ct:userid',
            'issuer' => 'privacy:metadata:ct:issuer',
            'achieved' => 'privacy:metadata:ct:achieved',
            'note' => 'privacy:metadata:ct:note',
            'recordedby' => 'privacy:metadata:ct:recordedby',
        ], 'privacy:metadata:ct');
        $collection->add_database_table(validation::CHECKS, [
            'userid' => 'privacy:metadata:valc:userid',
            'notes' => 'privacy:metadata:valc:notes',
        ], 'privacy:metadata:valc');
        $collection->add_database_table(validation::FINDINGS, [
            'ownerid' => 'privacy:metadata:valf:ownerid',
            'closedby' => 'privacy:metadata:valf:closedby',
            'createdby' => 'privacy:metadata:valf:createdby',
        ], 'privacy:metadata:valf');
        $collection->add_database_table(reasonable_adjustments::TABLE, [
            'userid' => 'privacy:metadata:radj:userid',
            'adjtype' => 'privacy:metadata:radj:adjtype',
            'details' => 'privacy:metadata:radj:details',
            'reason' => 'privacy:metadata:radj:reason',
            'approvedby' => 'privacy:metadata:radj:approvedby',
            'usermodified' => 'privacy:metadata:radj:usermodified',
            'timemodified' => 'privacy:metadata:radj:timemodified',
        ], 'privacy:metadata:radj');
        $collection->add_database_table(attempt_snapshots::TABLE, [
            'userid' => 'privacy:metadata:snap:userid',
            'grade' => 'privacy:metadata:snap:grade',
            'assessorid' => 'privacy:metadata:snap:assessorid',
            'feedback' => 'privacy:metadata:snap:feedback',
            'timemarked' => 'privacy:metadata:snap:timemarked',
        ], 'privacy:metadata:snap');
        $collection->add_database_table(declarations::TABLE, [
            'userid' => 'privacy:metadata:decl:userid',
            'ra' => 'privacy:metadata:decl:ra',
            'radetails' => 'privacy:metadata:decl:radetails',
            'lln' => 'privacy:metadata:decl:lln',
            'llndetails' => 'privacy:metadata:decl:llndetails',
            'rasource' => 'privacy:metadata:decl:rasource',
            'llnsource' => 'privacy:metadata:decl:llnsource',
            'usermodified' => 'privacy:metadata:decl:usermodified',
            'timemodified' => 'privacy:metadata:decl:timemodified',
        ], 'privacy:metadata:decl');
        $collection->add_database_table(\report_evidencereporter\local\before_marking::TABLE, [
            'userid' => 'privacy:metadata:ntf:userid',
            'timecreated' => 'privacy:metadata:ntf:timecreated',
        ], 'privacy:metadata:ntf');
        $collection->add_user_preference(
            \report_evidencereporter\local\before_marking::PREFERENCE,
            'privacy:metadata:preference:checkbeforemarking'
        );
        $collection->add_user_preference(observations::PREFERENCE, 'privacy:metadata:preference:obslayout');
        $collection->add_user_preference('report_evidencereporter_cmcategory', 'privacy:metadata:preference:cmcategory');
        $collection->add_database_table(declaration_defaults::TABLE, [
            'userid' => 'privacy:metadata:ddef:userid',
            'ra' => 'privacy:metadata:ddef:ra',
            'radetails' => 'privacy:metadata:ddef:radetails',
            'lln' => 'privacy:metadata:ddef:lln',
            'llndetails' => 'privacy:metadata:ddef:llndetails',
            'basis' => 'privacy:metadata:ddef:basis',
            'usermodified' => 'privacy:metadata:ddef:usermodified',
            'timemodified' => 'privacy:metadata:ddef:timemodified',
        ], 'privacy:metadata:ddef');
        $collection->add_database_table(\report_evidencereporter\local\tool_details::TABLE, [
            'reviewrequestedby' => 'privacy:metadata:tool:reviewrequestedby',
        ], 'privacy:metadata:tool');
        $collection->add_database_table(\report_evidencereporter\local\checklist_mappings::TABLE, [
            'usermodified' => 'privacy:metadata:clmap:usermodified',
            'timecreated' => 'privacy:metadata:clmap:timecreated',
        ], 'privacy:metadata:clmap');
        $collection->add_database_table(\report_evidencereporter\local\assignment_tasks::TABLE, [
            'usermodified' => 'privacy:metadata:task:usermodified',
            'timecreated' => 'privacy:metadata:task:timecreated',
            'timemodified' => 'privacy:metadata:task:timemodified',
        ], 'privacy:metadata:task');
        $collection->add_database_table(\report_evidencereporter\local\assignment_tasks::MAPS, [
            'usermodified' => 'privacy:metadata:tkmap:usermodified',
            'timecreated' => 'privacy:metadata:tkmap:timecreated',
        ], 'privacy:metadata:tkmap');
        $collection->add_database_table(\report_evidencereporter\local\notifications::LOG, [
            'userid' => 'privacy:metadata:nlog:userid',
            'kind' => 'privacy:metadata:nlog:kind',
            'timesent' => 'privacy:metadata:nlog:timesent',
        ], 'privacy:metadata:nlog');
        $collection->add_database_table(observations::TABLE, [
            'observerid' => 'privacy:metadata:obs:observerid',
            'createdby' => 'privacy:metadata:obs:createdby',
            'observedate' => 'privacy:metadata:obs:observedate',
            'setting' => 'privacy:metadata:obs:setting',
        ], 'privacy:metadata:obs');
        $collection->add_database_table(observations::LEARNERS, [
            'userid' => 'privacy:metadata:obsl:userid',
            'absent' => 'privacy:metadata:obsl:absent',
            'comment' => 'privacy:metadata:obsl:comment',
            'commentby' => 'privacy:metadata:obsl:commentby',
        ], 'privacy:metadata:obsl');
        $collection->add_database_table(observations::MARKS, [
            'userid' => 'privacy:metadata:obsm:userid',
            'mark' => 'privacy:metadata:obsm:mark',
            'comment' => 'privacy:metadata:obsm:comment',
            'markedby' => 'privacy:metadata:obsm:markedby',
        ], 'privacy:metadata:obsm');
        $collection->add_database_table(archives::USERS, [
            'userid' => 'privacy:metadata:arcu:userid',
            'filename' => 'privacy:metadata:arcu:filename',
        ], 'privacy:metadata:arcu');
        $collection->add_database_table(archives::TABLE, [
            'archivedby' => 'privacy:metadata:arc:archivedby',
        ], 'privacy:metadata:arc');
        $collection->add_database_table(appeals::TABLE, [
            'userid' => 'privacy:metadata:apl:userid',
            'decision' => 'privacy:metadata:apl:decision',
            'assessorid' => 'privacy:metadata:apl:assessorid',
            'grounds' => 'privacy:metadata:apl:grounds',
            'lodgedby' => 'privacy:metadata:apl:lodgedby',
            'reviewerid' => 'privacy:metadata:apl:reviewerid',
            'outcome' => 'privacy:metadata:apl:outcome',
            'nextsteps' => 'privacy:metadata:apl:nextsteps',
            'decidedby' => 'privacy:metadata:apl:decidedby',
            'externalto' => 'privacy:metadata:apl:externalto',
        ], 'privacy:metadata:apl');
        $collection->add_database_table(placements::TABLE, [
            'userid' => 'privacy:metadata:plc:userid',
            'workplace' => 'privacy:metadata:plc:workplace',
            'supervisorname' => 'privacy:metadata:plc:supervisorname',
            'supervisoremail' => 'privacy:metadata:plc:supervisoremail',
            'startdate' => 'privacy:metadata:plc:startdate',
            'enddate' => 'privacy:metadata:plc:enddate',
            'notes' => 'privacy:metadata:plc:notes',
            'createdby' => 'privacy:metadata:plc:createdby',
            'tokenby' => 'privacy:metadata:plc:tokenby',
            'verifiedby' => 'privacy:metadata:plc:verifiedby',
            'verifynote' => 'privacy:metadata:plc:verifynote',
        ], 'privacy:metadata:plc');
        $collection->add_database_table(placements::ENTRIES, [
            'entrydate' => 'privacy:metadata:plce:entrydate',
            'minutes' => 'privacy:metadata:plce:minutes',
            'activities' => 'privacy:metadata:plce:activities',
            'enteredby' => 'privacy:metadata:plce:enteredby',
            'supervisorcomment' => 'privacy:metadata:plce:supervisorcomment',
        ], 'privacy:metadata:plce');
        $collection->add_database_table(placements::SIGNOFFS, [
            'signedname' => 'privacy:metadata:plcs:signedname',
            'supervisoremail' => 'privacy:metadata:plcs:supervisoremail',
            'comment' => 'privacy:metadata:plcs:comment',
            'ip' => 'privacy:metadata:plcs:ip',
            'useragent' => 'privacy:metadata:plcs:useragent',
        ], 'privacy:metadata:plcs');
        $collection->add_external_location_link('supervisoremail', [
            'learner' => 'privacy:metadata:supervisoremail:learner',
            'workplace' => 'privacy:metadata:supervisoremail:workplace',
            'entries' => 'privacy:metadata:supervisoremail:entries',
        ], 'privacy:metadata:supervisoremail');
        $collection->add_database_table(release_hold::TABLE, [
            'userid' => 'privacy:metadata:hold:userid',
        ], 'privacy:metadata:hold');
        return $collection;
    }

    /**
     * Contexts with data for a user: their user context, if they have bulk downloads.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $sql = "SELECT DISTINCT ctx.id
                  FROM {context} ctx
                  JOIN {files} f ON f.contextid = ctx.id
                 WHERE ctx.contextlevel = :contextlevel AND ctx.instanceid = :userid
                   AND f.component = :component AND f.filearea IN (:filearea, :archivearea)";
        $contextlist->add_from_sql($sql, ['contextlevel' => CONTEXT_USER, 'userid' => $userid,
            'component' => 'report_evidencereporter', 'filearea' => bulk::FILEAREA,
            'archivearea' => archives::DOWNLOADAREA]);
        if (self::has_sample_data($userid) || self::has_archive_data($userid)) {
            $contextlist->add_system_context();
        }
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {" . reasonable_adjustments::TABLE . "} ra ON ra.cmid = ctx.instanceid
                 WHERE ctx.contextlevel = :modlevel AND (ra.userid = :u1 OR ra.usermodified = :u2)";
        $contextlist->add_from_sql($sql, ['modlevel' => CONTEXT_MODULE, 'u1' => $userid, 'u2' => $userid]);
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {" . attempt_snapshots::TABLE . "} sn ON sn.cmid = ctx.instanceid
                 WHERE ctx.contextlevel = :modlevel AND (sn.userid = :u1 OR sn.assessorid = :u2)";
        $contextlist->add_from_sql($sql, ['modlevel' => CONTEXT_MODULE, 'u1' => $userid, 'u2' => $userid]);
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {" . declarations::TABLE . "} d ON d.cmid = ctx.instanceid
                 WHERE ctx.contextlevel = :modlevel AND (d.userid = :u1 OR d.usermodified = :u2)";
        $contextlist->add_from_sql($sql, ['modlevel' => CONTEXT_MODULE, 'u1' => $userid, 'u2' => $userid]);
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {" . \report_evidencereporter\local\before_marking::TABLE . "} n ON n.cmid = ctx.instanceid
                 WHERE ctx.contextlevel = :modlevel AND n.userid = :u1";
        $contextlist->add_from_sql($sql, ['modlevel' => CONTEXT_MODULE, 'u1' => $userid]);
        // Observation sessions: observed, or observing, marking or commenting.
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {" . observations::TABLE . "} s ON s.cmid = ctx.instanceid
                 WHERE ctx.contextlevel = :modlevel
                   AND (s.observerid = :u1 OR s.createdby = :u2
                        OR EXISTS (SELECT 1 FROM {" . observations::LEARNERS . "} l
                                    WHERE l.sessionid = s.id AND (l.userid = :u3 OR l.commentby = :u4))
                        OR EXISTS (SELECT 1 FROM {" . observations::MARKS . "} m
                                    WHERE m.sessionid = s.id AND (m.userid = :u5 OR m.markedby = :u6)))";
        $contextlist->add_from_sql($sql, ['modlevel' => CONTEXT_MODULE, 'u1' => $userid, 'u2' => $userid, 'u3' => $userid,
            'u4' => $userid, 'u5' => $userid, 'u6' => $userid]);
        // RA and LLN defaults for the learner, or set by them, in courses and categories.
        $sql = "SELECT contextid FROM {" . declaration_defaults::TABLE . "} WHERE userid = :u1 OR usermodified = :u2";
        $contextlist->add_from_sql($sql, ['u1' => $userid, 'u2' => $userid]);
        // Status change log: the courses the learner's changes are in.
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {" . status_log::TABLE . "} s ON s.courseid = ctx.instanceid
                 WHERE ctx.contextlevel = :courselevel AND s.userid = :u1";
        $contextlist->add_from_sql($sql, ['courselevel' => CONTEXT_COURSE, 'u1' => $userid]);
        // Work placements: the learner's own, or ones the user set up, made a link for, verified or logged hours on.
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {" . placements::TABLE . "} p ON p.courseid = ctx.instanceid
                 WHERE ctx.contextlevel = :courselevel
                   AND (p.userid = :u1 OR p.createdby = :u2 OR p.tokenby = :u3 OR p.verifiedby = :u4
                        OR EXISTS (SELECT 1 FROM {" . placements::ENTRIES . "} e
                                    WHERE e.placementid = p.id AND e.enteredby = :u5))";
        $contextlist->add_from_sql($sql, ['courselevel' => CONTEXT_COURSE, 'u1' => $userid, 'u2' => $userid,
            'u3' => $userid, 'u4' => $userid, 'u5' => $userid]);
        // Appeals: the learner's own, or ones the user lodged, made the decision in, reviewed or decided.
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {" . appeals::TABLE . "} a ON a.courseid = ctx.instanceid
                 WHERE ctx.contextlevel = :courselevel
                   AND (a.userid = :u1 OR a.lodgedby = :u2 OR a.assessorid = :u3 OR a.reviewerid = :u4 OR a.decidedby = :u5)";
        $contextlist->add_from_sql($sql, ['courselevel' => CONTEXT_COURSE, 'u1' => $userid, 'u2' => $userid,
            'u3' => $userid, 'u4' => $userid, 'u5' => $userid]);
        return $contextlist;
    }

    /**
     * Users with data in a context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            $userlist->add_from_sql('createdby', 'SELECT createdby FROM {' . sampling::TABLE . '}', []);
            foreach (['userid', 'assessorid', 'removedby'] as $field) {
                $userlist->add_from_sql($field, "SELECT $field FROM {" . sampling::ITEMS . "} WHERE $field > 0", []);
            }
            foreach (self::validation_user_fields() as $table => $fields) {
                foreach ($fields as $field) {
                    $userlist->add_from_sql($field, "SELECT $field FROM {" . $table . "} WHERE $field > 0", []);
                }
            }
            $userlist->add_from_sql('userid', "SELECT userid FROM {" . archives::USERS . "}", []);
            $userlist->add_from_sql('archivedby', "SELECT archivedby FROM {" . archives::TABLE . "} WHERE archivedby > 0", []);
            return;
        }
        if (in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT])) {
            foreach (['userid', 'usermodified'] as $field) {
                $userlist->add_from_sql(
                    $field,
                    "SELECT $field FROM {" . declaration_defaults::TABLE . "} WHERE contextid = :contextid AND $field > 0",
                    ['contextid' => $context->id]
                );
            }
            if ($context->contextlevel == CONTEXT_COURSE) {
                $userlist->add_from_sql(
                    'userid',
                    "SELECT userid FROM {" . status_log::TABLE . "} WHERE courseid = :courseid",
                    ['courseid' => $context->instanceid]
                );
                foreach (['userid', 'lodgedby', 'assessorid', 'reviewerid', 'decidedby'] as $field) {
                    $userlist->add_from_sql(
                        $field,
                        "SELECT $field FROM {" . appeals::TABLE . "} WHERE courseid = :courseid AND $field > 0",
                        ['courseid' => $context->instanceid]
                    );
                }
                foreach (['userid', 'createdby', 'tokenby', 'verifiedby'] as $field) {
                    $userlist->add_from_sql(
                        $field,
                        "SELECT $field FROM {" . placements::TABLE . "} WHERE courseid = :courseid AND $field > 0",
                        ['courseid' => $context->instanceid]
                    );
                }
                $userlist->add_from_sql(
                    'enteredby',
                    "SELECT e.enteredby FROM {" . placements::ENTRIES . "} e
                       JOIN {" . placements::TABLE . "} p ON p.id = e.placementid
                      WHERE p.courseid = :courseid AND e.enteredby > 0",
                    ['courseid' => $context->instanceid]
                );
            }
            return;
        }
        if ($context->contextlevel == CONTEXT_MODULE) {
            foreach (['userid', 'usermodified'] as $field) {
                $userlist->add_from_sql(
                    $field,
                    "SELECT $field FROM {" . reasonable_adjustments::TABLE . "} WHERE cmid = :cmid AND $field > 0",
                    ['cmid' => $context->instanceid]
                );
            }
            foreach (['userid', 'assessorid'] as $field) {
                $userlist->add_from_sql(
                    $field,
                    "SELECT $field FROM {" . attempt_snapshots::TABLE . "} WHERE cmid = :cmid AND $field > 0",
                    ['cmid' => $context->instanceid]
                );
            }
            foreach (['userid', 'usermodified'] as $field) {
                $userlist->add_from_sql(
                    $field,
                    "SELECT $field FROM {" . declarations::TABLE . "} WHERE cmid = :cmid AND $field > 0",
                    ['cmid' => $context->instanceid]
                );
            }
            $userlist->add_from_sql(
                'userid',
                "SELECT userid FROM {" . \report_evidencereporter\local\before_marking::TABLE . "}
                  WHERE cmid = :cmid AND userid > 0",
                ['cmid' => $context->instanceid]
            );
            foreach (['observerid', 'createdby'] as $field) {
                $userlist->add_from_sql(
                    $field,
                    "SELECT $field FROM {" . observations::TABLE . "} WHERE cmid = :cmid AND $field > 0",
                    ['cmid' => $context->instanceid]
                );
            }
            $obsfields = [observations::LEARNERS => ['userid', 'commentby'], observations::MARKS => ['userid', 'markedby']];
            foreach ($obsfields as $table => $fields) {
                foreach ($fields as $field) {
                    $userlist->add_from_sql(
                        $field,
                        "SELECT t.$field FROM {" . $table . "} t
                           JOIN {" . observations::TABLE . "} s ON s.id = t.sessionid
                          WHERE s.cmid = :cmid AND t.$field > 0",
                        ['cmid' => $context->instanceid]
                    );
                }
            }
            return;
        }
        if ($context->contextlevel != CONTEXT_USER) {
            return;
        }
        foreach ([bulk::FILEAREA, archives::DOWNLOADAREA] as $area) {
            if (get_file_storage()->get_area_files($context->id, 'report_evidencereporter', $area, false, 'id', false)) {
                $userlist->add_user($context->instanceid);
            }
        }
    }

    /**
     * Export a user's bulk downloads.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_SYSTEM) {
                self::export_samples((int) $contextlist->get_user()->id);
                self::export_validations((int) $contextlist->get_user()->id);
                self::export_archives((int) $contextlist->get_user()->id);
            }
            if ($context->contextlevel == CONTEXT_MODULE) {
                self::export_adjustments($context, (int) $contextlist->get_user()->id);
                self::export_snapshots($context, (int) $contextlist->get_user()->id);
                self::export_observations($context, (int) $contextlist->get_user()->id);
            }
            if (in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT])) {
                self::export_defaults($context, (int) $contextlist->get_user()->id);
            }
            if ($context->contextlevel == CONTEXT_COURSE) {
                self::export_status_changes($context, (int) $contextlist->get_user()->id);
                self::export_placements($context, (int) $contextlist->get_user()->id);
                self::export_appeals($context, (int) $contextlist->get_user()->id);
            }
            if ($context->contextlevel == CONTEXT_USER && $context->instanceid == $contextlist->get_user()->id) {
                foreach (bulk::get_files((int) $context->instanceid) as $file) {
                    writer::with_context($context)->export_file([get_string('bulkdownloads', 'report_evidencereporter')], $file);
                }
            }
        }
    }

    /**
     * Delete all data in a context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            $DB->delete_records(sampling::ITEMS);
            $DB->delete_records(sampling::TABLE);
            $DB->delete_records(validation::JUDGEMENTS);
            $DB->delete_records(validation::CHECKS);
            $DB->delete_records(\report_evidencereporter\local\improvements::TABLE);
            $DB->delete_records(\report_evidencereporter\local\exports::TABLE);
            $DB->delete_records(\report_evidencereporter\local\reconciliation::TABLE);
            $DB->delete_records(\report_evidencereporter\local\credit_transfer::TABLE);
            $DB->delete_records(\report_evidencereporter\local\notifications::LOG);
            $DB->delete_records(\report_evidencereporter\local\validation_schedule::TABLE);
            $DB->delete_records(validation::VALIDATORS);
            $DB->delete_records(validation::FINDINGS);
            $DB->delete_records(validation::TABLE);
            archives::remove_users($DB->get_fieldset_select(archives::USERS, 'DISTINCT userid', '1 = 1'));
            $DB->set_field(archives::TABLE, 'archivedby', 0);
        }
        if ($context->contextlevel == CONTEXT_MODULE) {
            $DB->delete_records(reasonable_adjustments::TABLE, ['cmid' => $context->instanceid]);
            $DB->delete_records(attempt_snapshots::TABLE, ['cmid' => $context->instanceid]);
            $DB->delete_records(declarations::TABLE, ['cmid' => $context->instanceid]);
            $DB->delete_records(\report_evidencereporter\local\before_marking::TABLE, ['cmid' => $context->instanceid]);
            observations::delete_for_activity((int) $context->instanceid);
        }
        if (in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT])) {
            $DB->delete_records(declaration_defaults::TABLE, ['contextid' => $context->id]);
        }
        if ($context->contextlevel == CONTEXT_COURSE) {
            $DB->delete_records(status_log::TABLE, ['courseid' => $context->instanceid]);
            placements::delete_for_course((int) $context->instanceid);
            appeals::delete_for_course((int) $context->instanceid);
        }
        if ($context->contextlevel == CONTEXT_USER) {
            get_file_storage()->delete_area_files($context->id, 'report_evidencereporter', bulk::FILEAREA);
            get_file_storage()->delete_area_files($context->id, 'report_evidencereporter', archives::DOWNLOADAREA);
        }
    }

    /**
     * Delete a user's data in the approved contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_SYSTEM) {
                self::delete_sample_data([(int) $contextlist->get_user()->id]);
                archives::remove_users([(int) $contextlist->get_user()->id]);
                archives::anonymise_staff([(int) $contextlist->get_user()->id]);
            }
            if ($context->contextlevel == CONTEXT_MODULE) {
                self::delete_adjustments((int) $context->instanceid, [(int) $contextlist->get_user()->id]);
            }
            if (in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT])) {
                self::delete_defaults((int) $context->id, [(int) $contextlist->get_user()->id]);
            }
            if ($context->contextlevel == CONTEXT_COURSE) {
                self::delete_status_changes((int) $context->instanceid, [(int) $contextlist->get_user()->id]);
                placements::delete_for_course((int) $context->instanceid, [(int) $contextlist->get_user()->id]);
                placements::anonymise_staff((int) $context->instanceid, [(int) $contextlist->get_user()->id]);
                appeals::delete_for_course((int) $context->instanceid, [(int) $contextlist->get_user()->id]);
                appeals::anonymise_staff((int) $context->instanceid, [(int) $contextlist->get_user()->id]);
            }
            if ($context->contextlevel == CONTEXT_USER && $context->instanceid == $contextlist->get_user()->id) {
                get_file_storage()->delete_area_files($context->id, 'report_evidencereporter', bulk::FILEAREA);
                get_file_storage()->delete_area_files($context->id, 'report_evidencereporter', archives::DOWNLOADAREA);
            }
        }
    }

    /**
     * Delete data for the approved users in a context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            self::delete_sample_data(array_map('intval', $userlist->get_userids()));
            archives::remove_users(array_map('intval', $userlist->get_userids()));
            archives::anonymise_staff(array_map('intval', $userlist->get_userids()));
        }
        if ($context->contextlevel == CONTEXT_MODULE) {
            self::delete_adjustments((int) $context->instanceid, array_map('intval', $userlist->get_userids()));
        }
        if (in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT])) {
            self::delete_defaults((int) $context->id, array_map('intval', $userlist->get_userids()));
        }
        if ($context->contextlevel == CONTEXT_COURSE) {
            self::delete_status_changes((int) $context->instanceid, array_map('intval', $userlist->get_userids()));
            placements::delete_for_course((int) $context->instanceid, array_map('intval', $userlist->get_userids()));
            placements::anonymise_staff((int) $context->instanceid, array_map('intval', $userlist->get_userids()));
            appeals::delete_for_course((int) $context->instanceid, array_map('intval', $userlist->get_userids()));
            appeals::anonymise_staff((int) $context->instanceid, array_map('intval', $userlist->get_userids()));
        }
        if ($context->contextlevel == CONTEXT_USER && in_array($context->instanceid, $userlist->get_userids())) {
            get_file_storage()->delete_area_files($context->id, 'report_evidencereporter', bulk::FILEAREA);
            get_file_storage()->delete_area_files($context->id, 'report_evidencereporter', archives::DOWNLOADAREA);
        }
    }

    /**
     * Export RA and LLN defaults for the learner in a course or category, and those they set.
     *
     * @param \context $context
     * @param int $userid
     */
    protected static function export_defaults(\context $context, int $userid): void {
        global $DB;
        $records = $DB->get_records_select(
            declaration_defaults::TABLE,
            'contextid = :contextid AND (userid = :u1 OR usermodified = :u2)',
            ['contextid' => $context->id, 'u1' => $userid, 'u2' => $userid]
        );
        if (!$records) {
            return;
        }
        $data = [];
        foreach ($records as $record) {
            $answer = fn($v) => $v === null ? null : \core_privacy\local\request\transform::yesno((int) $v);
            $data[] = (object) [
                'foryou' => \core_privacy\local\request\transform::yesno((int) $record->userid === $userid),
                'foreveryone' => \core_privacy\local\request\transform::yesno((int) $record->userid === 0),
                'setbyyou' => \core_privacy\local\request\transform::yesno((int) $record->usermodified === $userid),
                // Details about another learner aren't exported to the person who set them.
                'ra' => (int) $record->userid === $userid || (int) $record->userid === 0 ? $answer($record->ra) : null,
                'radetails' => (int) $record->userid === $userid || (int) $record->userid === 0 ? $record->radetails : '',
                'lln' => (int) $record->userid === $userid || (int) $record->userid === 0 ? $answer($record->lln) : null,
                'llndetails' => (int) $record->userid === $userid || (int) $record->userid === 0 ? $record->llndetails : '',
                'basis' => $record->basis,
                'timemodified' => \core_privacy\local\request\transform::datetime($record->timemodified),
            ];
        }
        writer::with_context($context)->export_data(
            [get_string('privacy:path:ddef', 'report_evidencereporter')],
            (object) ['defaults' => $data]
        );
    }

    /**
     * Export a learner's status changes in a course.
     *
     * @param \context $context
     * @param int $userid
     */
    protected static function export_status_changes(\context $context, int $userid): void {
        global $DB;
        $records = $DB->get_records(
            status_log::TABLE,
            ['courseid' => $context->instanceid, 'userid' => $userid],
            'activitydate, id'
        );
        if (!$records) {
            return;
        }
        $data = [];
        foreach ($records as $record) {
            $data[] = (object) [
                'unit' => format_string((string) $DB->get_field('competency', 'idnumber', ['id' => $record->competencyid])),
                'status' => get_string('vetisstatus_' . $record->status, 'report_evidencereporter'),
                'reason' => get_string('vetisreason_' . $record->reason, 'report_evidencereporter'),
                'activitydate' => \core_privacy\local\request\transform::datetime($record->activitydate),
                'recorded' => \core_privacy\local\request\transform::datetime($record->timecreated),
            ];
        }
        writer::with_context($context)->export_data(
            [get_string('datasourcestatuschanges', 'report_evidencereporter')],
            (object) ['changes' => $data]
        );
    }

    /**
     * Export a user's appeals in a course: their own in full, and those they lodged for someone, made the decision
     * in, reviewed or decided.
     *
     * @param \context $context
     * @param int $userid
     */
    protected static function export_appeals(\context $context, int $userid): void {
        $time = fn($t) => $t ? \core_privacy\local\request\transform::datetime($t) : '';
        $own = [];
        $involved = [];
        foreach (appeals::for_course((int) $context->instanceid) as $appeal) {
            if ((int) $appeal->userid === $userid) {
                $own[] = (object) [
                    'appealed' => appeals::subject($appeal),
                    'decision' => $appeal->decision,
                    'grounds' => $appeal->grounds,
                    'lodged' => $time((int) $appeal->timelodged),
                    'status' => appeals::status_text($appeal),
                    'due' => $time((int) $appeal->duedate),
                    'outcome' => $appeal->outcome,
                    'nextsteps' => $appeal->nextsteps,
                    'decided' => $time((int) $appeal->timedecided),
                    'externalreview' => $appeal->externalto,
                ];
            } else {
                $roles = [];
                foreach (['lodgedby', 'assessorid', 'reviewerid', 'decidedby'] as $field) {
                    if ((int) $appeal->$field === $userid) {
                        $roles[] = $field;
                    }
                }
                if ($roles) {
                    $involved[] = (object) ['appealed' => appeals::subject($appeal), 'lodged' => $time((int) $appeal->timelodged),
                        'yourpart' => implode(', ', $roles)];
                }
            }
        }
        if ($own || $involved) {
            writer::with_context($context)->export_data(
                [get_string('appeals', 'report_evidencereporter')],
                (object) ['yourappeals' => $own, 'appealsyouworkedon' => $involved]
            );
        }
    }

    /**
     * Export a user's work placements in a course: their own (with every entry and sign-off), and those they set up,
     * made a supervisor's link for, verified or logged hours on.
     *
     * @param \context $context
     * @param int $userid
     */
    protected static function export_placements(\context $context, int $userid): void {
        $time = fn($t) => $t ? \core_privacy\local\request\transform::datetime($t) : '';
        $own = [];
        $involved = [];
        foreach (placements::for_course((int) $context->instanceid) as $placement) {
            $entries = placements::entries((int) $placement->id);
            $loggedhere = array_filter($entries, fn($e) => (int) $e->enteredby === $userid);
            if ((int) $placement->userid === $userid) {
                $own[] = (object) [
                    'workplace' => $placement->workplace,
                    'supervisor' => $placement->supervisorname,
                    'supervisoremail' => $placement->supervisoremail,
                    'start' => $time((int) $placement->startdate),
                    'end' => $time((int) $placement->enddate),
                    'hoursrequired' => placements::hours((int) $placement->minutesrequired),
                    'entries' => array_values(array_map(fn($e) => (object) [
                        'date' => $time((int) $e->entrydate),
                        'hours' => placements::hours((int) $e->minutes),
                        'activities' => $e->activities,
                        'status' => placements::status_text($e),
                        'hoursconfirmed' => placements::hours((int) $e->confirmedminutes),
                        'supervisorcomment' => $e->supervisorcomment,
                        'loggedbyyou' => \core_privacy\local\request\transform::yesno((int) $e->enteredby === $userid),
                    ], $entries)),
                    'signoffs' => array_values(array_map(fn($so) => (object) [
                        'signedname' => $so->signedname,
                        'signed' => $time((int) $so->timesigned),
                        'report' => $so->comment,
                    ], placements::signoffs((int) $placement->id))),
                ];
            } else if (
                in_array($userid, [(int) $placement->createdby, (int) $placement->tokenby, (int) $placement->verifiedby], true)
                    || $loggedhere
            ) {
                $involved[] = (object) [
                    'workplace' => $placement->workplace,
                    'setup' => \core_privacy\local\request\transform::yesno((int) $placement->createdby === $userid),
                    'linkmade' => \core_privacy\local\request\transform::yesno((int) $placement->tokenby === $userid),
                    'verified' => (int) $placement->verifiedby === $userid ? (string) $placement->verifynote : '',
                    'hoursyoulogged' => placements::hours((int) array_sum(array_map(fn($e) => (int) $e->minutes, $loggedhere))),
                ];
            }
        }
        if ($own || $involved) {
            writer::with_context($context)->export_data(
                [get_string('plctitle', 'report_evidencereporter')],
                (object) ['yourplacements' => $own, 'placementsyouworkedon' => $involved]
            );
        }
    }

    /**
     * Delete learners' status changes in a course.
     *
     * @param int $courseid
     * @param int[] $userids
     */
    protected static function delete_status_changes(int $courseid, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $DB->delete_records_select(status_log::TABLE, "courseid = :courseid AND userid $in", ['courseid' => $courseid] + $params);
    }

    /**
     * Delete RA and LLN defaults for learners in a course or category, and anonymise those they set.
     *
     * @param int $contextid
     * @param int[] $userids
     */
    protected static function delete_defaults(int $contextid, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['contextid'] = $contextid;
        $DB->delete_records_select(declaration_defaults::TABLE, "contextid = :contextid AND userid $in", $params);
        $DB->set_field_select(
            declaration_defaults::TABLE,
            'usermodified',
            0,
            "contextid = :contextid AND usermodified $in",
            $params
        );
        declaration_defaults::reset_cache();
    }

    /**
     * Whether a user appears in any validation sample.
     *
     * @param int $userid
     * @return bool
     */
    protected static function has_sample_data(int $userid): bool {
        global $DB;
        foreach (self::validation_user_fields() as $table => $fields) {
            foreach ($fields as $field) {
                if ($DB->record_exists($table, [$field => $userid])) {
                    return true;
                }
            }
        }
        return $DB->record_exists(sampling::TABLE, ['createdby' => $userid])
            || $DB->record_exists_select(
                sampling::ITEMS,
                'userid = :u1 OR assessorid = :u2 OR removedby = :u3',
                ['u1' => $userid, 'u2' => $userid, 'u3' => $userid]
            );
    }

    /**
     * Export a user's part in validation samples: judgements of theirs that were drawn, samples they drew, judgements
     * they assessed and swaps they made.
     *
     * @param int $userid
     */
    protected static function export_samples(int $userid): void {
        global $DB;
        $context = \context_system::instance();
        $folder = [get_string('sampling', 'report_evidencereporter')];
        $time = fn($t) => $t ? \core_privacy\local\request\transform::datetime($t) : null;
        $item = fn($i) => [
            'sample' => format_string((string) $DB->get_field(sampling::TABLE, 'name', ['id' => $i->sampleid])),
            'unit' => (string) $DB->get_field('competency', 'shortname', ['id' => $i->competencyid]),
            'result' => $i->result,
            'mark' => $i->mark,
            'judged' => $time((int) $i->judged),
            'swappedout' => \core_privacy\local\request\transform::yesno($i->removed),
            'swapreason' => $i->removedreason,
            'timeswapped' => $time((int) $i->timeremoved),
        ];
        $data = [
            'drawn' => array_values(array_map($item, $DB->get_records(sampling::ITEMS, ['userid' => $userid], 'id'))),
            'assessed' => array_values(array_map($item, $DB->get_records(sampling::ITEMS, ['assessorid' => $userid], 'id'))),
            'swapped' => array_values(array_map($item, $DB->get_records(sampling::ITEMS, ['removedby' => $userid], 'id'))),
            'samplesdrawn' => array_values(array_map(
                fn($s) => ['name' => format_string($s->name),
                'timecreated' => $time((int) $s->timecreated)],
                $DB->get_records(sampling::TABLE, ['createdby' => $userid], 'id')
            )),
        ];
        if (array_filter($data)) {
            writer::with_context($context)->export_data($folder, (object) $data);
        }
    }

    /**
     * Is the user in a course archive, or did they make one?
     *
     * @param int $userid
     * @return bool
     */
    protected static function has_archive_data(int $userid): bool {
        global $DB;
        return $DB->record_exists(archives::USERS, ['userid' => $userid])
            || $DB->record_exists(archives::TABLE, ['archivedby' => $userid]);
    }

    /**
     * Export the course archives a user is in (and the evidence file kept for them), and those they made.
     *
     * @param int $userid
     */
    protected static function export_archives(int $userid): void {
        global $DB;
        $context = \context_system::instance();
        $time = fn($t) => \core_privacy\local\request\transform::datetime($t);
        $in = [];
        $files = [];
        foreach ($DB->get_records(archives::USERS, ['userid' => $userid]) as $row) {
            $archive = archives::get((int) $row->archiveid);
            if (!$archive) {
                continue;
            }
            $in[] = (object) ['course' => $archive->coursename, 'archived' => $time((int) $archive->timearchived),
                'keepuntil' => $time((int) $archive->keepuntil), 'file' => $row->filename, 'status' => $row->status];
            // Only their own file from the archive.
            if (!isset($files[(int) $archive->id])) {
                $files[(int) $archive->id] = archives::files((int) $archive->id);
            }
            $file = $row->filename !== '' ? ($files[(int) $archive->id][$row->filename] ?? null) : null;
            if ($file) {
                writer::with_context($context)->export_file(
                    [get_string('archives', 'report_evidencereporter'), $archive->shortname],
                    $file
                );
            }
        }
        $made = [];
        foreach ($DB->get_records(archives::TABLE, ['archivedby' => $userid]) as $archive) {
            $made[] = (object) ['course' => $archive->coursename, 'archived' => $time((int) $archive->timearchived)];
        }
        if ($in || $made) {
            writer::with_context($context)->export_data(
                [get_string('archives', 'report_evidencereporter')],
                (object) ['archivesyouarein' => $in, 'archivesyoumade' => $made]
            );
        }
    }

    /**
     * Delete users' sample data: their own judgements leave the samples; as staff they're anonymised, so the record
     * of the sample stays intact.
     *
     * @param int[] $userids
     */
    protected static function delete_sample_data(array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $DB->delete_records_select(sampling::ITEMS, "userid $in", $params);
        // What samples were made to cover names assessors: take those names out.
        $names = [];
        foreach ($userids as $userid) {
            if ($user = \core_user::get_user($userid)) {
                $names[] = fullname($user);
            }
        }
        if ($names) {
            $anon = get_string('privacy:anonymousperson', 'report_evidencereporter');
            foreach ($DB->get_records_select(sampling::TABLE, 'coverage IS NOT NULL', [], '', 'id, coverage') as $s) {
                $DB->set_field(
                    sampling::TABLE,
                    'coverage',
                    self::replace_names((string) $s->coverage, $names, $anon),
                    ['id' => $s->id]
                );
            }
            foreach ($DB->get_records_select(sampling::ITEMS, 'covers IS NOT NULL', [], '', 'id, covers') as $i) {
                $DB->set_field(
                    sampling::ITEMS,
                    'covers',
                    self::replace_names((string) $i->covers, $names, $anon),
                    ['id' => $i->id]
                );
            }
        }
        $DB->set_field_select(sampling::ITEMS, 'assessorid', 0, "assessorid $in", $params);
        $DB->set_field_select(sampling::ITEMS, 'removedby', 0, "removedby $in", $params);
        $DB->set_field_select(sampling::TABLE, 'createdby', 0, "createdby $in", $params);
        $DB->delete_records_select(\report_evidencereporter\local\notifications::LOG, "userid $in", $params);
        $DB->set_field_select(
            \report_evidencereporter\local\tool_details::TABLE,
            'reviewrequestedby',
            0,
            "reviewrequestedby $in",
            $params
        );
        // Validations stay as the RTO's record; the people in them are anonymised.
        $DB->set_field_select(validation::TABLE, 'createdby', 0, "createdby $in", $params);
        $DB->set_field_select(validation::TABLE, 'finalisedby', 0, "finalisedby $in", $params);
        $DB->execute(
            "UPDATE {" . validation::VALIDATORS . "} SET userid = 0, name = :anon, credentials = '' WHERE userid $in",
            ['anon' => get_string('privacy:anonymousvalidator', 'report_evidencereporter')] + $params
        );
        $DB->set_field_select(validation::VALIDATORS, 'confirmedby', 0, "confirmedby $in", $params);
        $DB->set_field_select(validation::JUDGEMENTS, 'userid', 0, "userid $in", $params);
        $DB->set_field_select(validation::CHECKS, 'userid', 0, "userid $in", $params);
        $DB->set_field_select(validation::FINDINGS, 'reviewedby', 0, "reviewedby $in", $params);
        foreach (['ownerid', 'createdby', 'closedby', 'reviewedby'] as $field) {
            $DB->set_field_select(\report_evidencereporter\local\improvements::TABLE, $field, 0, "$field $in", $params);
        }
        $DB->set_field_select(\report_evidencereporter\local\validation_schedule::TABLE, 'userid', 0, "userid $in", $params);
        $DB->set_field_select(validation::FINDINGS, 'ownerid', 0, "ownerid $in", $params);
        $DB->set_field_select(validation::FINDINGS, 'closedby', 0, "closedby $in", $params);
        $DB->set_field_select(validation::FINDINGS, 'createdby', 0, "createdby $in", $params);
        // The export register stays as the RTO's record of what was sent; the people in it are anonymised, and a
        // learner's name leaves the file name.
        $exports = \report_evidencereporter\local\exports::TABLE;
        $DB->set_field_select($exports, 'userid', 0, "userid $in", $params);
        $DB->set_field_select($exports, 'notedby', 0, "notedby $in", $params);
        $DB->set_field_select(\report_evidencereporter\local\reconciliation::TABLE, 'userid', 0, "userid $in", $params);
        $DB->delete_records_select(\report_evidencereporter\local\credit_transfer::TABLE, "userid $in", $params);
        $DB->set_field_select(\report_evidencereporter\local\credit_transfer::TABLE, 'recordedby', 0, "recordedby $in", $params);
        $DB->execute(
            "UPDATE {" . $exports . "} SET learnerid = 0, filename = :anon WHERE learnerid $in",
            ['anon' => get_string('privacy:anonymousexport', 'report_evidencereporter')] + $params
        );
    }

    /**
     * Replace people's names inside a JSON list of values (a sample's coverage, or what an item covers).
     *
     * @param string $json
     * @param string[] $names
     * @param string $anon
     * @return string
     */
    protected static function replace_names(string $json, array $names, string $anon): string {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return $json;
        }
        array_walk_recursive($data, function (&$value) use ($names, $anon) {
            if (is_string($value) && in_array($value, $names, true)) {
                $value = $anon;
            }
        });
        return json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Tables and fields in the validation log that hold user IDs.
     *
     * @return array table => fields
     */
    protected static function validation_user_fields(): array {
        return [
            validation::TABLE => ['createdby', 'finalisedby'],
            validation::VALIDATORS => ['userid', 'confirmedby'],
            validation::JUDGEMENTS => ['userid'],
            validation::CHECKS => ['userid'],
            \report_evidencereporter\local\validation_schedule::TABLE => ['userid'],
            validation::FINDINGS => ['ownerid', 'closedby', 'reviewedby', 'createdby'],
            \report_evidencereporter\local\improvements::TABLE => ['ownerid', 'createdby', 'closedby', 'reviewedby'],
            \report_evidencereporter\local\exports::TABLE => ['userid', 'notedby', 'learnerid'],
            \report_evidencereporter\local\reconciliation::TABLE => ['userid'],
            \report_evidencereporter\local\credit_transfer::TABLE => ['userid', 'recordedby'],
            \report_evidencereporter\local\notifications::LOG => ['userid'],
            \report_evidencereporter\local\tool_details::TABLE => ['reviewrequestedby'],
            \report_evidencereporter\local\checklist_mappings::TABLE => ['usermodified'],
            \report_evidencereporter\local\assignment_tasks::TABLE => ['usermodified'],
            \report_evidencereporter\local\assignment_tasks::MAPS => ['usermodified'],
        ];
    }

    /**
     * Export a user's part in validations: as validator, as recorder of judgements, as owner of actions, and the
     * validations they started or finalised.
     *
     * @param int $userid
     */
    protected static function export_validations(int $userid): void {
        global $DB;
        $time = fn($t) => $t ? \core_privacy\local\request\transform::datetime($t) : null;
        $name = fn($id) => format_string((string) $DB->get_field(validation::TABLE, 'name', ['id' => $id]));
        $data = [
            'validator' => array_values(array_map(fn($v) => [
                'validation' => $name($v->validationid),
                'name' => $v->name,
                'organisation' => $v->organisation,
                'credentials' => $v->credentials,
                'designed' => \core_privacy\local\request\transform::yesno($v->designed),
                'delivered' => \core_privacy\local\request\transform::yesno($v->delivered),
                'independent' => \core_privacy\local\request\transform::yesno($v->independent),
                'declared' => $time((int) $v->timedeclared),
                'confirmed' => $time((int) $v->timeconfirmed),
                'confirmnote' => $v->confirmnote,
            ], $DB->get_records(validation::VALIDATORS, ['userid' => $userid], 'id'))),
            'confirmationsrecorded' => array_values(array_map(fn($v) => [
                'validation' => $name($v->validationid),
                'validator' => $v->name,
                'note' => $v->confirmnote,
                'time' => $time((int) $v->timeconfirmed),
            ], $DB->get_records_select(
                validation::VALIDATORS,
                'confirmedby = :userid AND userid <> :same',
                ['userid' => $userid, 'same' => $userid],
                'id'
            ))),
            'judgementsrecorded' => array_values(array_map(fn($j) => [
                'validation' => $name($j->validationid),
                'judgement' => $j->judgement,
                'notes' => $j->notes,
                'time' => $time((int) $j->timemodified),
            ], $DB->get_records(validation::JUDGEMENTS, ['userid' => $userid], 'id'))),
            'checksrecorded' => array_values(array_map(fn($c) => [
                'validation' => $name($c->validationid),
                'check' => $c->checkname,
                'response' => $c->response,
                'notes' => $c->notes,
                'time' => $time((int) $c->timemodified),
            ], $DB->get_records(validation::CHECKS, ['userid' => $userid], 'id'))),
            'improvements' => array_values(array_map(fn($c) => [
                'source' => $c->source,
                'finding' => $c->finding,
                'action' => $c->action,
                'status' => $c->status,
                'closednote' => $c->closednote,
                'effective' => $c->effective,
                'raised' => $time((int) $c->timecreated),
            ], $DB->get_records_select(
                \report_evidencereporter\local\improvements::TABLE,
                'ownerid = :u1 OR createdby = :u2 OR closedby = :u3 OR reviewedby = :u4',
                ['u1' => $userid, 'u2' => $userid, 'u3' => $userid, 'u4' => $userid],
                'id'
            ))),
            'riskratings' => array_values(array_map(fn($r) => [
                'unit' => (string) $DB->get_field('competency', 'shortname', ['id' => $r->competencyid]),
                'risk' => $r->risk,
                'notes' => $r->notes,
                'time' => $time((int) $r->timecreated),
            ], $DB->get_records(\report_evidencereporter\local\validation_schedule::TABLE, ['userid' => $userid], 'id'))),
            'actions' => array_values(array_map(fn($f) => [
                'validation' => $name($f->validationid),
                'finding' => $f->finding,
                'action' => $f->action,
                'due' => $time((int) $f->duedate),
                'status' => $f->status,
            ], $DB->get_records_select(
                validation::FINDINGS,
                'ownerid = :u1 OR closedby = :u2',
                ['u1' => $userid, 'u2' => $userid],
                'id'
            ))),
            'exports' => array_values(array_map(fn($e) => [
                'type' => $e->type,
                'file' => $e->filename,
                'covers' => $e->description,
                'sha256' => $e->sha256,
                'sentto' => $e->sentto,
                'exportedbyyou' => \core_privacy\local\request\transform::yesno((int) $e->userid === $userid),
                'aboutyou' => \core_privacy\local\request\transform::yesno((int) $e->learnerid === $userid),
                'time' => $time((int) $e->timecreated),
            ], $DB->get_records_select(
                \report_evidencereporter\local\exports::TABLE,
                'userid = :u1 OR learnerid = :u2 OR notedby = :u3',
                ['u1' => $userid, 'u2' => $userid, 'u3' => $userid],
                'id'
            ))),
            'credittransfers' => array_values(array_map(fn($c) => [
                'unit' => (string) $DB->get_field('competency', 'idnumber', ['id' => $c->competencyid]),
                'issuer' => $c->issuer,
                'achieved' => $c->achieved ? $time((int) $c->achieved) : '',
                'verified' => $c->verified,
                'note' => $c->note,
                'aboutyou' => \core_privacy\local\request\transform::yesno((int) $c->userid === $userid),
                'time' => $time((int) $c->timecreated),
            ], $DB->get_records_select(
                \report_evidencereporter\local\credit_transfer::TABLE,
                'userid = :cu1 OR recordedby = :cu2',
                ['cu1' => $userid, 'cu2' => $userid],
                'id'
            ))),
            'reconciliations' => array_values(array_map(fn($r) => [
                'file' => $r->filename,
                'sha256' => $r->sha256,
                'totals' => $r->totals,
                'time' => $time((int) $r->timecreated),
            ], $DB->get_records(\report_evidencereporter\local\reconciliation::TABLE, ['userid' => $userid], 'id'))),
            'validations' => array_values(array_map(
                fn($v) => ['name' => format_string($v->name), 'started' => $time((int) $v->timecreated),
                    'finalised' => $time((int) $v->timefinalised)],
                $DB->get_records_select(
                    validation::TABLE,
                    'createdby = :u1 OR finalisedby = :u2',
                    ['u1' => $userid, 'u2' => $userid],
                    'id'
                )
            )),
        ];
        if (array_filter($data)) {
            writer::with_context(\context_system::instance())->export_data(
                [get_string('validationlog', 'report_evidencereporter')],
                (object) $data
            );
        }
    }

    /**
     * Export reasonable adjustments in an activity: those made for the user, and those they recorded.
     *
     * @param \context $context Module context
     * @param int $userid
     */
    protected static function export_adjustments(\context $context, int $userid): void {
        global $DB;
        $item = fn($r) => [
            'adjustment' => reasonable_adjustments::type_label($r->adjtype),
            'details' => $r->details,
            'reason' => $r->reason,
            'approvedby' => $r->approvedby,
            'timemodified' => \core_privacy\local\request\transform::datetime($r->timemodified),
        ];
        $data = [
            'madeforyou' => array_values(array_map($item, $DB->get_records(
                reasonable_adjustments::TABLE,
                ['cmid' => $context->instanceid, 'userid' => $userid],
                'id'
            ))),
            'recordedbyyou' => array_values(array_map($item, $DB->get_records(
                reasonable_adjustments::TABLE,
                ['cmid' => $context->instanceid, 'usermodified' => $userid],
                'id'
            ))),
        ];
        $answers = fn($r) => [
            'reasonableadjustment' => $r->ra === null ? '' : \core_privacy\local\request\transform::yesno($r->ra),
            'radetails' => $r->radetails,
            'lln' => $r->lln === null ? '' : \core_privacy\local\request\transform::yesno($r->lln),
            'llndetails' => $r->llndetails,
            'timemodified' => \core_privacy\local\request\transform::datetime($r->timemodified),
        ];
        $data['tooldetailsreported'] = array_values(array_map(
            fn($n) => ['timecreated' => \core_privacy\local\request\transform::datetime($n->timecreated)],
            $DB->get_records(\report_evidencereporter\local\before_marking::TABLE, ['cmid' => $context->instanceid,
                'userid' => $userid], 'id')
        ));
        $foryou = $DB->get_record(declarations::TABLE, ['cmid' => $context->instanceid, 'userid' => $userid]);
        $data['raandllnforyou'] = $foryou ? $answers($foryou) : [];
        $data['raandllnrecordedbyyou'] = array_values(array_map($answers, $DB->get_records(
            declarations::TABLE,
            ['cmid' => $context->instanceid, 'usermodified' => $userid],
            'id'
        )));
        if (array_filter($data)) {
            writer::with_context($context)->export_data([get_string('adjustments', 'report_evidencereporter')], (object) $data);
        }
    }

    /**
     * Delete users' reasonable adjustment data in an activity: adjustments made for them go; as the staff member who
     * recorded one, they're anonymised.
     *
     * @param int $cmid
     * @param int[] $userids
     */
    protected static function delete_adjustments(int $cmid, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['cmid'] = $cmid;
        $DB->delete_records_select(reasonable_adjustments::TABLE, "cmid = :cmid AND userid $in", $params);
        $DB->set_field_select(reasonable_adjustments::TABLE, 'usermodified', 0, "cmid = :cmid AND usermodified $in", $params);
        $DB->delete_records_select(attempt_snapshots::TABLE, "cmid = :cmid AND userid $in", $params);
        $DB->set_field_select(attempt_snapshots::TABLE, 'assessorid', 0, "cmid = :cmid AND assessorid $in", $params);
        $DB->delete_records_select(declarations::TABLE, "cmid = :cmid AND userid $in", $params);
        $DB->set_field_select(declarations::TABLE, 'usermodified', 0, "cmid = :cmid AND usermodified $in", $params);
        $DB->delete_records_select(release_hold::TABLE, "cmid = :cmid AND userid $in", $params);
        self::delete_observations($cmid, $userids);
        $DB->set_field_select(
            \report_evidencereporter\local\before_marking::TABLE,
            'userid',
            0,
            "cmid = :cmid AND userid $in",
            $params
        );
    }

    /**
     * Export observation sessions in an activity: the occasions the user was observed on (marks and comments), and the
     * sessions they observed.
     *
     * @param \context $context Module context
     * @param int $userid
     */
    protected static function export_observations(\context $context, int $userid): void {
        global $DB;
        $time = fn($t) => $t ? \core_privacy\local\request\transform::datetime($t) : null;
        $observed = array_map(fn($o) => [
            'date' => $o->date,
            'setting' => $o->setting,
            'observer' => $o->observer,
            'yes' => $o->yes,
            'no' => $o->no,
            'comments' => $o->comments,
            'overallcomments' => $o->overall,
        ], observations::occasions((int) $context->instanceid, $userid));
        $sessions = array_values(array_map(fn($s) => [
            'date' => $time((int) $s->observedate),
            'setting' => $s->setting,
            'observer' => \core_privacy\local\request\transform::yesno((int) $s->observerid === $userid),
            'started' => \core_privacy\local\request\transform::yesno((int) $s->createdby === $userid),
        ], $DB->get_records_select(
            observations::TABLE,
            'cmid = ? AND (observerid = ? OR createdby = ?)',
            [$context->instanceid, $userid, $userid],
            'id'
        )));
        if ($observed || $sessions) {
            writer::with_context($context)->export_data(
                [get_string('obstitle', 'report_evidencereporter')],
                (object) ['observedon' => $observed, 'sessionsyouobserved' => $sessions]
            );
        }
    }

    /**
     * Delete users' observation data in an activity: as learners, their marks and comments go; as the assessor who
     * observed, marked or commented, they're anonymised.
     *
     * @param int $cmid
     * @param int[] $userids
     */
    protected static function delete_observations(int $cmid, array $userids): void {
        global $DB;
        $sessionids = $DB->get_fieldset_select(observations::TABLE, 'id', 'cmid = ?', [$cmid]);
        if (!$sessionids || !$userids) {
            return;
        }
        [$sin, $sparams] = $DB->get_in_or_equal($sessionids, SQL_PARAMS_NAMED, 's');
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $params = $sparams + $uparams;
        $DB->delete_records_select(observations::MARKS, "sessionid $sin AND userid $uin", $params);
        $DB->delete_records_select(observations::LEARNERS, "sessionid $sin AND userid $uin", $params);
        $DB->set_field_select(observations::MARKS, 'markedby', 0, "sessionid $sin AND markedby $uin", $params);
        $DB->set_field_select(observations::LEARNERS, 'commentby', 0, "sessionid $sin AND commentby $uin", $params);
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'v');
        $uparams['cmid'] = $cmid;
        $DB->set_field_select(observations::TABLE, 'observerid', 0, "cmid = :cmid AND observerid $uin", $uparams);
        $DB->set_field_select(observations::TABLE, 'createdby', 0, "cmid = :cmid AND createdby $uin", $uparams);
    }

    /**
     * Export attempt snapshots in an activity: the user's own attempts, and those they marked.
     *
     * @param \context $context Module context
     * @param int $userid
     */
    protected static function export_snapshots(\context $context, int $userid): void {
        global $DB;
        $item = fn($r) => [
            'attempt' => (int) $r->attemptno,
            'grade' => $r->grade,
            'feedback' => array_map(fn($p) => $p['text'], json_decode((string) $r->feedback, true) ?: []),
            'timemarked' => \core_privacy\local\request\transform::datetime($r->timemarked),
        ];
        $data = [
            'yourattempts' => array_values(array_map($item, $DB->get_records(
                attempt_snapshots::TABLE,
                ['cmid' => $context->instanceid, 'userid' => $userid],
                'attemptno'
            ))),
            'attemptsyoumarked' => array_values(array_map($item, $DB->get_records(
                attempt_snapshots::TABLE,
                ['cmid' => $context->instanceid, 'assessorid' => $userid],
                'attemptno'
            ))),
        ];
        if (array_filter($data)) {
            writer::with_context($context)->export_data([get_string('snapattempts', 'report_evidencereporter')], (object) $data);
        }
    }

    /**
     * Export the user's preferences.
     *
     * @param int $userid
     */
    public static function export_user_preferences(int $userid) {
        $value = get_user_preferences(\report_evidencereporter\local\before_marking::PREFERENCE, null, $userid);
        if ($value !== null) {
            writer::export_user_preference(
                'report_evidencereporter',
                \report_evidencereporter\local\before_marking::PREFERENCE,
                \core_privacy\local\request\transform::yesno($value),
                get_string('privacy:metadata:preference:checkbeforemarking', 'report_evidencereporter')
            );
        }
        $category = get_user_preferences('report_evidencereporter_cmcategory', null, $userid);
        if ($category !== null) {
            writer::export_user_preference(
                'report_evidencereporter',
                'report_evidencereporter_cmcategory',
                $category,
                get_string('privacy:metadata:preference:cmcategory', 'report_evidencereporter')
            );
        }
        $layout = get_user_preferences(observations::PREFERENCE, null, $userid);
        if ($layout !== null) {
            writer::export_user_preference(
                'report_evidencereporter',
                observations::PREFERENCE,
                $layout,
                get_string('privacy:metadata:preference:obslayout', 'report_evidencereporter')
            );
        }
    }
}
