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

/**
 * Settings and admin menu links for Evidence Reporter.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$ADMIN->add('reports', new admin_externalpage(
    'report_evidencereporter_compliance',
    get_string('cmtitle', 'report_evidencereporter'),
    new moodle_url('/report/evidencereporter/compliance.php'),
    'report/evidencereporter:validate'
));
$ADMIN->add('reports', new admin_externalpage(
    'report_evidencereporter_archives',
    get_string('archives', 'report_evidencereporter'),
    new moodle_url('/report/evidencereporter/archives.php'),
    'report/evidencereporter:archives'
));
$ADMIN->add('reports', new admin_externalpage(
    'report_evidencereporter_bulk',
    get_string('bulkdownloads', 'report_evidencereporter'),
    new moodle_url('/report/evidencereporter/bulk.php'),
    'report/evidencereporter:bulkdownload'
));
$ADMIN->add('reports', new admin_externalpage(
    'report_evidencereporter_sampling',
    \report_evidencereporter\local\terms::str('sampling'),
    new moodle_url('/report/evidencereporter/sampling.php'),
    'report/evidencereporter:bulkdownload'
));
$ADMIN->add('reports', new admin_externalpage(
    'report_evidencereporter_validation',
    \report_evidencereporter\local\terms::str('validationlog'),
    new moodle_url('/report/evidencereporter/validation.php'),
    'report/evidencereporter:validate'
));
$ADMIN->add('reports', new admin_externalpage(
    'report_evidencereporter_improvements',
    get_string('ciregister', 'report_evidencereporter'),
    new moodle_url('/report/evidencereporter/improvements.php'),
    'report/evidencereporter:improvements'
));
$ADMIN->add('reports', new admin_externalpage(
    'report_evidencereporter_exports',
    get_string('exportregister', 'report_evidencereporter'),
    new moodle_url('/report/evidencereporter/exports.php'),
    'report/evidencereporter:viewexports'
));
$ADMIN->add('reports', new admin_externalpage(
    'report_evidencereporter_reconcile',
    get_string('reconcile', 'report_evidencereporter'),
    new moodle_url('/report/evidencereporter/reconcile.php'),
    'report/evidencereporter:reconcile',
    !\report_evidencereporter\local\sms_export::is_enabled()
));
$ADMIN->add('reports', new admin_externalpage(
    'report_evidencereporter_validationschedule',
    \report_evidencereporter\local\terms::str('schedule'),
    new moodle_url('/report/evidencereporter/schedule.php'),
    'report/evidencereporter:validate'
));

// Emails page: beside the plugin's settings where that category exists yet, otherwise under Reports.
$ADMIN->add($ADMIN->locate('reportplugins') ? 'reportplugins' : 'reports', new admin_externalpage(
    'report_evidencereporter_emails',
    get_string('emails', 'report_evidencereporter'),
    new moodle_url('/report/evidencereporter/emails.php'),
    'moodle/site:config'
));

if ($hassiteconfig && $settings) {
    // Emails: their wording is edited on its own page.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/emailsheading',
        get_string('settings_emails', 'report_evidencereporter'),
        get_string('settings_emails_desc', 'report_evidencereporter', html_writer::link(
            new moodle_url('/report/evidencereporter/emails.php'),
            get_string('emails', 'report_evidencereporter')
        ))
    ));
    // Terminology.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/termsheading',
        get_string('settings_terms', 'report_evidencereporter'),
        ''
    ));
    $settings->add(new admin_setting_configselect(
        'report_evidencereporter/profile',
        get_string('settings_profile', 'report_evidencereporter'),
        get_string('settings_profile_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\terms::AU_VET,
        \report_evidencereporter\local\terms::get_profiles()
    ));
    $setting = new admin_setting_configcheckbox(
        'report_evidencereporter/releasehold',
        get_string('settings_releasehold', 'report_evidencereporter'),
        get_string('settings_releasehold_desc', 'report_evidencereporter'),
        1
    );
    $setting->set_updatedcallback('report_evidencereporter_releasehold_updated');
    $settings->add($setting);
    $settings->add(new admin_setting_configcheckbox(
        'report_evidencereporter/releaseholdgroups',
        get_string('settings_releaseholdgroups', 'report_evidencereporter'),
        get_string('settings_releaseholdgroups_desc', 'report_evidencereporter'),
        1
    ));
    $setting = new admin_setting_configselect(
        'report_evidencereporter/newrules',
        get_string('settings_newrules', 'report_evidencereporter'),
        get_string('settings_newrules_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\rule_outcomes::NEW_COURSE,
        \report_evidencereporter\local\rule_outcomes::setting_choices()
    );
    $setting->set_updatedcallback('report_evidencereporter_newrules_updated');
    $settings->add($setting);

    $settings->add(new \report_evidencereporter\admin\setting_frameworkprofiles());

    // Work placements.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/placementsheading',
        get_string('settings_placements', 'report_evidencereporter'),
        ''
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/placementlinkdays',
        get_string('settings_placementlinkdays', 'report_evidencereporter'),
        get_string('settings_placementlinkdays_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\placements::LINK_DAYS,
        PARAM_INT
    ));

    // Appeals.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/appealsheading',
        get_string('settings_appeals', 'report_evidencereporter'),
        ''
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/appealdays',
        get_string('settings_appealdays', 'report_evidencereporter'),
        get_string('settings_appealdays_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\appeals::DUE_DAYS,
        PARAM_INT
    ));

    // Course archives.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/archivesheading',
        get_string('settings_archives', 'report_evidencereporter'),
        get_string('settings_archives_desc', 'report_evidencereporter')
    ));
    $settings->add(new admin_setting_configcheckbox(
        'report_evidencereporter/archiveauto',
        get_string('settings_archiveauto', 'report_evidencereporter'),
        get_string('settings_archiveauto_desc', 'report_evidencereporter'),
        1
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/archivedays',
        get_string('settings_archivedays', 'report_evidencereporter'),
        get_string('settings_archivedays_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\archives::AFTER_DAYS,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/archiveyears',
        get_string('settings_archiveyears', 'report_evidencereporter'),
        get_string('settings_archiveyears_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\archives::KEEP_YEARS,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/archivepartsize',
        get_string('settings_archivepartsize', 'report_evidencereporter'),
        get_string('settings_archivepartsize_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\archives::PART_MB,
        PARAM_INT
    ));

    // Branding.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/brandingheading',
        get_string('settings_branding', 'report_evidencereporter'),
        get_string('settings_branding_desc', 'report_evidencereporter')
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/orgname',
        get_string('settings_orgname', 'report_evidencereporter'),
        get_string('settings_orgname_desc', 'report_evidencereporter'),
        ''
    ));
    $settings->add(new admin_setting_configstoredfile(
        'report_evidencereporter/logo',
        get_string('settings_logo', 'report_evidencereporter'),
        get_string('settings_logo_desc', 'report_evidencereporter'),
        'logo',
        0,
        ['maxfiles' => 1, 'accepted_types' => ['.png', '.jpg', '.jpeg']]
    ));
    $settings->add(new admin_setting_configtextarea(
        'report_evidencereporter/documentheader',
        get_string('settings_documentheader', 'report_evidencereporter'),
        get_string('settings_documentheader_desc', 'report_evidencereporter'),
        '',
        PARAM_TEXT,
        60,
        3
    ));
    $settings->add(new admin_setting_configtextarea(
        'report_evidencereporter/documentfooter',
        get_string('settings_documentfooter', 'report_evidencereporter'),
        get_string('settings_documentfooter_desc', 'report_evidencereporter'),
        '',
        PARAM_TEXT,
        60,
        3
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/filenamepattern',
        get_string('settings_filenamepattern', 'report_evidencereporter'),
        get_string('settings_filenamepattern_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\branding::DEFAULT_FILENAME,
        PARAM_TEXT,
        60
    ));

    // Dates and times.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/datesheading',
        get_string('settings_dates', 'report_evidencereporter'),
        get_string('settings_dates_desc', 'report_evidencereporter')
    ));
    [$datechoices, $timechoices] = \report_evidencereporter\local\dates::get_choices();
    $settings->add(new admin_setting_configselect(
        'report_evidencereporter/dateformat',
        get_string('settings_dateformat', 'report_evidencereporter'),
        get_string('settings_dateformat_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\dates::SITE,
        $datechoices
    ));
    $settings->add(new admin_setting_configselect(
        'report_evidencereporter/timeformat',
        get_string('settings_timeformat', 'report_evidencereporter'),
        get_string('settings_timeformat_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\dates::SITE,
        $timechoices
    ));

    // Before marking.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/beforemarkingheading',
        get_string('settings_beforemarking', 'report_evidencereporter'),
        get_string('settings_beforemarking_desc', 'report_evidencereporter')
    ));
    $toolfields = [];
    foreach (\report_evidencereporter\local\tool_details::get_fields() as $field) {
        $toolfields[$field] = \report_evidencereporter\local\tool_details::field_label($field);
    }
    $settings->add(new admin_setting_configmulticheckbox(
        'report_evidencereporter/toolrequired',
        get_string('settings_toolrequired', 'report_evidencereporter'),
        get_string('settings_toolrequired_desc', 'report_evidencereporter'),
        ['toolversion' => 1, 'reviewdate' => 1, 'reviewedby' => 1],
        $toolfields
    ));

    // Learner feedback on assessments.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/feedbackheading',
        get_string('settings_feedback', 'report_evidencereporter'),
        get_string('settings_feedback_desc', 'report_evidencereporter')
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/feedbackmin',
        get_string('settings_feedbackmin', 'report_evidencereporter'),
        get_string('settings_feedbackmin_desc', 'report_evidencereporter'),
        5,
        PARAM_INT
    ));

    // Summary sections and sign-off.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/sectionsheading',
        get_string('settings_sections', 'report_evidencereporter'),
        ''
    ));
    foreach (['evidencedetail', 'attempts', 'toolreviews', 'signoff'] as $section) {
        $settings->add(new admin_setting_configcheckbox(
            'report_evidencereporter/show' . $section,
            get_string('settings_show' . $section, 'report_evidencereporter'),
            get_string('settings_show' . $section . '_desc', 'report_evidencereporter'),
            1
        ));
    }
    $settings->add(new admin_setting_configcheckbox(
        'report_evidencereporter/packassessorguides',
        get_string('settings_packassessorguides', 'report_evidencereporter'),
        get_string('settings_packassessorguides_desc', 'report_evidencereporter'),
        1
    ));
    $settings->add(new admin_setting_configcheckbox(
        'report_evidencereporter/packpreusereviews',
        get_string('settings_packpreusereviews', 'report_evidencereporter'),
        get_string('settings_packpreusereviews_desc', 'report_evidencereporter'),
        1
    ));
    $settings->add(new admin_setting_configcheckbox(
        'report_evidencereporter/packchangehistory',
        get_string('settings_packchangehistory', 'report_evidencereporter'),
        get_string('settings_packchangehistory_desc', 'report_evidencereporter'),
        1
    ));
    // Validation schedule: years between validations by risk (the Standards allow at most five).
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/scheduleheading',
        get_string('settings_schedule', 'report_evidencereporter'),
        get_string('settings_schedule_desc', 'report_evidencereporter')
    ));
    $yearchoices = array_combine(range(1, 5), range(1, 5));
    foreach (\report_evidencereporter\local\validation_schedule::DEFAULT_YEARS as $risk => $years) {
        $settings->add(new admin_setting_configselect(
            'report_evidencereporter/validationyears' . $risk,
            get_string('settings_validationyears' . $risk, 'report_evidencereporter'),
            '',
            $years,
            $yearchoices
        ));
    }
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/signoffheading',
        get_string('settings_signoffheading', 'report_evidencereporter'),
        get_string('settings_signoffheading_desc', 'report_evidencereporter'),
        ''
    ));
    $settings->add(new admin_setting_configtextarea(
        'report_evidencereporter/signoffstatement',
        get_string('settings_signoffstatement', 'report_evidencereporter'),
        get_string('settings_signoffstatement_desc', 'report_evidencereporter'),
        '',
        PARAM_TEXT,
        60,
        4
    ));

    // Gradebook adjustments: penalties in an assessment's own category.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/adjustmentsheading',
        get_string('settings_adjustments', 'report_evidencereporter'),
        get_string('settings_adjustments_desc', 'report_evidencereporter')
    ));
    $settings->add(new admin_setting_configselect(
        'report_evidencereporter/adjustmentdetail',
        get_string('settings_adjustmentdetail', 'report_evidencereporter'),
        get_string('settings_adjustmentdetail_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\grade_adjustment::DETAIL_FULL,
        [
            'full' => get_string('settings_adjustmentdetail_full', 'report_evidencereporter'),
            'flag' => get_string('settings_adjustmentdetail_flag', 'report_evidencereporter'),
            'off' => get_string('settings_adjustmentdetail_off', 'report_evidencereporter'),
        ]
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/integritywords',
        get_string('settings_integritywords', 'report_evidencereporter'),
        get_string('settings_integritywords_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\grade_adjustment::DEFAULT_INTEGRITY_WORDS,
        PARAM_TEXT,
        60
    ));

    // The assessor's marking page.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/markingheading',
        get_string('settings_marking', 'report_evidencereporter'),
        get_string('settings_marking_desc', 'report_evidencereporter')
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/markingamber',
        get_string('settings_markingamber', 'report_evidencereporter'),
        get_string('settings_markingamber_desc', 'report_evidencereporter'),
        7,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/snapattempts',
        get_string('settings_snapattempts', 'report_evidencereporter'),
        get_string('settings_snapattempts_desc', 'report_evidencereporter'),
        3,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/markingred',
        get_string('settings_markingred', 'report_evidencereporter'),
        get_string('settings_markingred_desc', 'report_evidencereporter'),
        14,
        PARAM_INT
    ));

    // Assessor credentials, read from custom user profile fields.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/credentialsheading',
        get_string('settings_credentials', 'report_evidencereporter'),
        get_string('settings_credentials_desc', 'report_evidencereporter')
    ));
    $settings->add(new admin_setting_configmultiselect(
        'report_evidencereporter/credentialfields',
        get_string('settings_credentialfields', 'report_evidencereporter'),
        get_string('settings_credentialfields_desc', 'report_evidencereporter'),
        [],
        \report_evidencereporter\local\credentials::field_choices()
    ));
    $settings->add(new admin_setting_configselect(
        'report_evidencereporter/credentialduefield',
        get_string('settings_credentialduefield', 'report_evidencereporter'),
        get_string('settings_credentialduefield_desc', 'report_evidencereporter'),
        '',
        \report_evidencereporter\local\credentials::date_field_choices()
    ));

    // Unit results for a student management system: Australian VET only.
    if (\report_evidencereporter\local\sms_export::is_enabled()) {
        $settings->add(new admin_setting_heading(
            'report_evidencereporter/smsheading',
            get_string('settings_sms', 'report_evidencereporter'),
            get_string('settings_sms_desc', 'report_evidencereporter')
        ));
        $settings->add(new admin_setting_configselect(
            'report_evidencereporter/reportingstandard',
            get_string('settings_reportingstandard', 'report_evidencereporter'),
            get_string('settings_reportingstandard_desc', 'report_evidencereporter'),
            \report_evidencereporter\local\sms_export::STANDARD_AVETMISS,
            \report_evidencereporter\local\sms_export::get_standard_options()
        ));
        $settings->add(new admin_setting_configtext(
            'report_evidencereporter/vetisfrom',
            get_string('settings_vetisfrom', 'report_evidencereporter'),
            get_string('settings_vetisfrom_desc', 'report_evidencereporter'),
            '',
            '/^(\d{4}-\d{2}-\d{2})?$/',
            12
        ));
        $settings->hide_if(
            'report_evidencereporter/vetisfrom',
            'report_evidencereporter/reportingstandard',
            'neq',
            \report_evidencereporter\local\sms_export::STANDARD_VETIS
        );
        foreach (\report_evidencereporter\local\sms_export::DEFAULT_CODES as $outcome => $code) {
            $settings->add(new admin_setting_configtext(
                'report_evidencereporter/smscode_' . $outcome,
                get_string(
                    'settings_smscode',
                    'report_evidencereporter',
                    get_string('smsoutcome_' . $outcome, 'report_evidencereporter')
                ),
                get_string('settings_smscode_desc', 'report_evidencereporter'),
                $code,
                PARAM_TEXT,
                8
            ));
            $settings->hide_if(
                'report_evidencereporter/smscode_' . $outcome,
                'report_evidencereporter/reportingstandard',
                'neq',
                \report_evidencereporter\local\sms_export::STANDARD_CUSTOM
            );
        }
        $settings->add(new admin_setting_configselect(
            'report_evidencereporter/smsdateformat',
            get_string('settings_smsdateformat', 'report_evidencereporter'),
            get_string('settings_smsdateformat_desc', 'report_evidencereporter'),
            'dmy',
            \report_evidencereporter\local\sms_export::get_date_choices()
        ));
        $settings->add(new admin_setting_configtext(
            'report_evidencereporter/smsrplcourses',
            get_string('settings_smsrplcourses', 'report_evidencereporter'),
            get_string('settings_smsrplcourses_desc', 'report_evidencereporter'),
            '',
            PARAM_TEXT
        ));
    }

    // Reasonable adjustments made for learners (not the gradebook adjustments above).
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/radjheading',
        get_string('settings_radj', 'report_evidencereporter'),
        get_string('settings_radj_desc', 'report_evidencereporter')
    ));
    $settings->add(new admin_setting_configmulticheckbox(
        'report_evidencereporter/radjprofiles',
        get_string('settings_radjprofiles', 'report_evidencereporter'),
        get_string('settings_radjprofiles_desc', 'report_evidencereporter'),
        [\report_evidencereporter\local\terms::AU_VET => 1, \report_evidencereporter\local\terms::UK_APPRENTICESHIP => 1],
        \report_evidencereporter\local\terms::get_profiles()
    ));
    $settings->add(new admin_setting_configcheckbox(
        'report_evidencereporter/radjlearner',
        get_string('settings_radjlearner', 'report_evidencereporter'),
        get_string('settings_radjlearner_desc', 'report_evidencereporter'),
        1
    ));
    $settings->add(new admin_setting_configcheckbox(
        'report_evidencereporter/radjreasons',
        get_string('settings_radjreasons', 'report_evidencereporter'),
        get_string('settings_radjreasons_desc', 'report_evidencereporter'),
        0
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/ranonetext',
        get_string('settings_ranonetext', 'report_evidencereporter'),
        get_string('settings_ranonetext_desc', 'report_evidencereporter'),
        '',
        PARAM_TEXT,
        60
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/llnnonetext',
        get_string('settings_llnnonetext', 'report_evidencereporter'),
        get_string('settings_llnnonetext_desc', 'report_evidencereporter'),
        '',
        PARAM_TEXT,
        60
    ));

    // Similarity checks (Turnitin, Ouriginal, Copyleaks...) through Moodle's plagiarism API.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/similarityheading',
        get_string('settings_similarity', 'report_evidencereporter'),
        get_string('settings_similarity_desc', 'report_evidencereporter')
    ));
    $settings->add(new admin_setting_configselect(
        'report_evidencereporter/similarity',
        get_string('settings_similarityshow', 'report_evidencereporter'),
        get_string('settings_similarityshow_desc', 'report_evidencereporter'),
        \report_evidencereporter\local\similarity::SHOW_SUMMARY,
        [
            'off' => get_string('settings_similarityshow_off', 'report_evidencereporter'),
            'summary' => get_string('settings_similarityshow_summary', 'report_evidencereporter'),
            'packs' => get_string('settings_similarityshow_packs', 'report_evidencereporter'),
        ]
    ));

    // Organisation name and sign-off statement per terminology profile (e.g. "X TAFE" and "X University").
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/profilebrandingheading',
        get_string('settings_profilebranding', 'report_evidencereporter'),
        get_string('settings_profilebranding_desc', 'report_evidencereporter')
    ));
    foreach (\report_evidencereporter\local\terms::get_profiles() as $profile => $profilename) {
        $settings->add(new admin_setting_configtext(
            'report_evidencereporter/orgname_' . $profile,
            get_string('settings_orgname_profile', 'report_evidencereporter', $profilename),
            '',
            ''
        ));
        $settings->add(new admin_setting_configtextarea(
            'report_evidencereporter/signoffstatement_' . $profile,
            get_string('settings_signoffstatement_profile', 'report_evidencereporter', $profilename),
            '',
            '',
            PARAM_TEXT,
            60,
            2
        ));
    }

    // Learner progress report.
    $settings->add(new admin_setting_heading(
        'report_evidencereporter/progressheading',
        get_string('settings_progress', 'report_evidencereporter'),
        get_string('settings_progress_desc', 'report_evidencereporter')
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/progressinactivedays',
        get_string('settings_progressinactivedays', 'report_evidencereporter'),
        get_string('settings_progressinactivedays_desc', 'report_evidencereporter'),
        30,
        PARAM_INT,
        4
    ));
    $settings->add(new admin_setting_configtext(
        'report_evidencereporter/progressbehind',
        get_string('settings_progressbehind', 'report_evidencereporter'),
        get_string('settings_progressbehind_desc', 'report_evidencereporter'),
        25,
        PARAM_INT,
        4
    ));

    // Evidence sources found on this site.
    if ($ADMIN->fulltree) {
        $items = [];
        foreach (\report_evidencereporter\local\sources::all() as $source) {
            $items[] = html_writer::tag('strong', s($source->get_name())) . ': ' . s($source->get_description());
        }
        if (\report_evidencereporter\local\question_evidence::is_available()) {
            $items[] = html_writer::tag('strong', s(get_string('questionsheading', 'report_evidencereporter'))) . ': '
                . s(get_string(
                    'sourcedesc_questions',
                    'report_evidencereporter',
                    implode(', ', \report_evidencereporter\local\question_mappings::get_source_names())
                ));
        }
        $settings->add(new admin_setting_heading(
            'report_evidencereporter/sourcesheading',
            get_string('settings_sources', 'report_evidencereporter'),
            get_string('settings_sources_desc', 'report_evidencereporter') . html_writer::alist($items)
        ));
    }
}
if ($ADMIN->locate('competencies') && get_config('core_competency', 'enabled')) {
    $ADMIN->add('competencies', new admin_externalpage(
        'report_evidencereporter_frameworkadd',
        get_string('fwadd_title', 'report_evidencereporter'),
        new moodle_url('/report/evidencereporter/frameworkadd.php'),
        'moodle/competency:competencymanage'
    ));
}
