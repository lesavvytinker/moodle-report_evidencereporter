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
 * The validation report: one PDF for a validation or pre-use review, with everything in the record (what was
 * validated, the validators and their declarations, each judgement or check, the summary, findings and actions) and
 * its sign-off and fingerprint. Laid out with generous space between sections so it reads easily on paper.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validation_report {
    /** @var float Space before each section, in points (on top of the section heading's own). */
    private const SECTION_GAP = 16;

    /** @var float Space between items inside a section, in points. */
    private const ITEM_GAP = 8;

    /**
     * Constructor.
     *
     * @param stdClass $validation
     * @param bool $redactlearners Show sampled learners as "Learner 1", "Learner 2"...
     * @param bool $showindependence Show independence warnings
     */
    public function __construct(
        /** @var stdClass The validation. */
        private stdClass $validation,
        /** @var bool Hide learners' names. */
        private bool $redactlearners = false,
        /** @var bool Show independence warnings: for staff and auditors, not in a learner's own evidence pack. */
        private bool $showindependence = true
    ) {
    }

    /**
     * File name.
     *
     * @return string
     */
    public function get_filename(): string {
        $name = terms::str(
            validation::is_preuse($this->validation) ? 'vreportfile_pre' : 'vreportfile_post',
            format_string($this->validation->name)
        );
        return clean_filename(trim(preg_replace('/\s+/', ' ', $name))) . '.pdf';
    }

    /**
     * The report as a PDF.
     *
     * @return string PDF bytes
     */
    public function build_pdf(): string {
        return evidence_pack::render_pdf($this->get_title(), pdf_style::apply(evidence_pack::branded_html($this->build_html())));
    }

    /**
     * Title.
     *
     * @return string
     */
    public function get_title(): string {
        return terms::str(validation::is_preuse($this->validation) ? 'vreporttitle_pre' : 'vreporttitle_post');
    }

    /**
     * The report as HTML for the PDF renderer.
     *
     * @return string
     */
    public function build_html(): string {
        global $DB;
        $v = $this->validation;
        $id = (int) $v->id;
        $final = validation::is_final($v);
        $preuse = validation::is_preuse($v);
        $str = fn($key, $a = null) => terms::str($key, $a);

        $html = '<h1>' . s($this->get_title()) . '</h1>'
            . '<p style="font-size:12pt;">' . s(format_string($v->name)) . '</p>';
        if (!$final) {
            $html .= pdf_style::space(4) . '<table cellpadding="6" width="100%"><tr><td style="background-color:#fff3cd;'
                . 'border:0.6px solid #e0b84a;"><strong>' . s($str('vreportdraft')) . '</strong></td></tr></table>';
        }

        if ($this->showindependence && validation::not_independent($v)) {
            $html .= pdf_style::space(4) . '<table cellpadding="6" width="100%"><tr><td style="background-color:#f8d7da;'
                . 'border:0.6px solid #b02a37;"><strong>' . s($str('validationnotindependent')) . '</strong><br>'
                . s($str('validationnotindependent_desc')) . '</td></tr></table>';
        }

        // What was validated.
        $rows = [$str('validationtype') => $str('validationtype_' . $v->type)];
        if ($preuse) {
            $cm = validation::get_tool($v);
            $rows[$str('preusetool')] = $cm ? $cm->get_formatted_name() . ' — ' . format_string($cm->get_course()->fullname)
                . ' (' . format_string($cm->get_course()->shortname) . ')' : $str('preusetoolgone');
            $rows[$str('preuseversion')] = trim((string) $v->toolversion) !== '' ? $v->toolversion : $str('toolfactnotset');
            if (validation::is_stale($v)) {
                $rows[$str('preusestale')] = $str('vreportstale', tool_details::get((int) $v->cmid)->toolversion);
            }
            if ($changed = validation::changed_parts($v)) {
                $rows[$str('preusechanged')] = tool_fingerprint::describe($changed);
            }
        } else {
            $sample = $DB->get_record(sampling::TABLE, ['id' => $v->sampleid]);
            $rows[$str('validationsample')] = $sample ? format_string($sample->name) . ' — ' . $str(
                'sampledrawcode',
                ['code' => $sample->seed, 'check' => substr($sample->populationhash, 0, 8)]
            ) : '-';
        }
        $rows[$str('validationstatus')] = $final ? $str('validationstatus_final') : $str('validationstatus_draft');
        $rows[$str('validationstartedby')] = $this->person((int) $v->createdby) . ', ' . dates::datetime((int) $v->timecreated);
        if ($final) {
            $rows[$str('validationfinalisedby')] = $this->person((int) $v->finalisedby) . ', '
                . dates::datetime((int) $v->timefinalised);
        }
        $html .= $this->section($str('vreportrecord')) . $this->label_table($rows);

        // Validators.
        $html .= $this->section($str('validators'));
        $validators = validation::get_validators($id);
        if ($validators) {
            $html .= '<table border="1" cellpadding="5" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
                . '<td width="17%">' . s($str('validatorname')) . '</td>'
                . '<td width="14%">' . s($str('validatororganisation')) . '</td>'
                . '<td width="24%">' . s($str('validatorcredentials')) . '</td>'
                . '<td width="11%">' . s($str('validatorroles')) . '</td>'
                . '<td width="13%">' . s($str('validatordeclaration')) . '</td>'
                . '<td width="21%">' . s($str('validatorconfirmation')) . '</td></tr>';
            $reviewed = validation::reviewed_hash($v);
            foreach ($validators as $r) {
                $roles = array_filter([
                    $r->designed ? $str('validatordesignedshort') : '',
                    $r->delivered ? $str('validatordeliveredshort') : '',
                    $r->independent ? $str('validatorindependentshort') : '',
                ]);
                $files = array_map(fn($f) => $f->get_filename(), validation::confirmation_files((int) $r->id));
                $html .= '<tr><td width="17%">' . s($r->name) . ($r->userid ? '' : '<br><small>'
                    . s($str('validatorexternalshort')) . '</small>') . '</td>'
                    . '<td width="14%">' . s((string) $r->organisation) . '</td>'
                    . '<td width="24%">' . nl2br(s((string) $r->credentials)) . '</td>'
                    . '<td width="11%">' . s(implode(', ', $roles)) . '</td>'
                    . '<td width="13%">' . s($r->declared ? $str('validatordeclaredon', dates::date((int) $r->timedeclared))
                        : $str('validatornotdeclared')) . '</td>'
                    . '<td width="21%">' . s(validation::confirmation_text($r, $reviewed))
                    . ($files ? '<br><small>' . s($str('validatorconfirmfileslist', implode(', ', $files))) . '</small>' : '')
                    . '</td></tr>';
            }
            $html .= '</table>';
        } else {
            $html .= $this->muted($str('vreportnone'));
        }
        if ($this->showindependence && ($warnings = validation::independence_warnings($v))) {
            $html .= pdf_style::space(self::ITEM_GAP) . '<p><strong>' . s($str('vreportwarnings')) . '</strong></p><ul>';
            foreach ($warnings as $warning) {
                $html .= '<li>' . s($warning) . '</li>';
            }
            $html .= '</ul>';
        }

        // The checks of the tool, or the sampled judgements.
        $html .= $preuse ? $this->checks_html($v) : $this->judgements_html($v);

        // Summary.
        if (trim((string) $v->summary) !== '') {
            $html .= $this->section($str('validationsummary')) . '<p>' . nl2br(s($v->summary)) . '</p>';
        }

        // Findings and actions.
        $html .= $this->section($str('validationfindings'));
        $findings = validation::get_findings($id);
        if ($findings) {
            $html .= '<table border="1" cellpadding="5" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
                . '<td width="14%">' . s($str('validationfindingtype')) . '</td>'
                . '<td width="24%">' . s($str('validationfinding')) . '</td>'
                . '<td width="22%">' . s($str('validationaction')) . '</td>'
                . '<td width="14%">' . s($str('validationactionowner')) . '</td>'
                . '<td width="12%">' . s($str('validationactiondue')) . '</td>'
                . '<td width="14%">' . s($str('validationactionstatus')) . '</td></tr>';
            foreach ($findings as $f) {
                $status = '';
                if ($f->type === 'improvement') {
                    $status = $f->status === 'closed'
                        ? s($str('validationactionstatus_closed')) . '<br><small>' . s((string) $f->closednote) . ' — '
                            . s($this->person((int) $f->closedby)) . ', ' . s(dates::date((int) $f->timeclosed)) . '</small>'
                        : s($str('validationactionstatus_open'));
                }
                $html .= '<tr><td width="14%">' . s($str('validationfinding_' . $f->type)) . '</td>'
                    . '<td width="24%">' . nl2br(s((string) $f->finding)) . (!empty($f->createdby)
                        ? '<br><span style="color:#5f6b76;font-size:8.5pt;">' . s($str(
                            'validationfindingaddedby',
                            $this->person((int) $f->createdby)
                        )) . '</span>' : '') . '</td>'
                    . '<td width="22%">' . nl2br(s((string) $f->action)) . '</td>'
                    . '<td width="14%">' . s($f->ownerid ? $this->person((int) $f->ownerid) : '') . '</td>'
                    . '<td width="12%">' . s($f->duedate ? dates::date((int) $f->duedate) : '') . '</td>'
                    . '<td width="14%">' . $status . '</td></tr>';
            }
            $html .= '</table>';
        } else {
            $html .= $this->muted($str('vreportnone'));
        }

        // Supporting documents.
        $html .= $this->section($str('vdocs'));
        $documents = validation_documents::get($id);
        if ($documents) {
            $html .= '<table border="1" cellpadding="5" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
                . '<td width="38%">' . s($str('vdocsname')) . '</td>'
                . '<td width="30%">' . s($str('vdocsadded')) . '</td>'
                . '<td width="10%">' . s($str('vdocssize')) . '</td>'
                . '<td width="22%">' . s($str('vdocsfingerprint')) . '</td></tr>';
            foreach ($documents as $doc) {
                $html .= '<tr><td width="38%">' . s($doc->get_filename()) . '</td>'
                    . '<td width="30%">' . s(validation_documents::added_by($doc)) . '</td>'
                    . '<td width="10%">' . s(display_size((int) $doc->get_filesize())) . '</td>'
                    . '<td width="22%"><span style="font-size:7.5pt;">' . s($doc->get_contenthash()) . '</span></td></tr>';
            }
            $html .= '</table>' . pdf_style::space(self::ITEM_GAP) . $this->muted($str('vdocsnote'));
        } else {
            $html .= $this->muted($str('vreportnone'));
        }

        // Sign-off.
        $html .= $this->section($str('vreportsignoff'));
        if ($final) {
            $verified = validation::verify($v);
            $html .= $this->label_table([
                $str('validationfinalisedby') => $this->person((int) $v->finalisedby) . ', '
                    . dates::datetime((int) $v->timefinalised),
                $str('validationfingerprint') => (string) $v->contenthash,
                $str('vreportverified') => $verified ? $str('validationfingerprintok')
                    : $str('validationfingerprintchanged'),
            ]) . pdf_style::space(self::ITEM_GAP) . $this->muted($str('vreportfingerprintnote'));
        } else {
            $missing = validation::missing($v);
            $html .= $this->muted($str('vreportnotsigned'));
            if ($missing) {
                $html .= '<ul>';
                foreach ($missing as $item) {
                    $html .= '<li>' . s($item) . '</li>';
                }
                $html .= '</ul>';
            }
        }
        $html .= pdf_style::space(self::SECTION_GAP) . $this->muted($str('vreportgenerated', dates::datetime(time())));
        return $html;
    }

    /**
     * A pre-use review's checks, each with the tool's facts as kept.
     *
     * @param stdClass $v
     * @return string
     */
    private function checks_html(stdClass $v): string {
        $str = fn($key, $a = null) => terms::str($key, $a);
        $facts = validation::get_facts($v);
        $checks = validation::get_checks((int) $v->id);
        $html = $this->section($str('preusechecks'));
        $first = true;
        foreach (array_keys(tool_review::CHECKS) as $check) {
            $c = $checks[$check] ?? null;
            $answer = $c && $c->response !== '' ? $str('preuseresponse_' . $c->response) : $str('preuseresponsenone');
            $rows = '<tr><td colspan="2" width="100%" style="background-color:#f7f8fa;font-size:10.5pt;"><strong>'
                . s($str('preusecheck_' . $check)) . '</strong><br><span style="color:#5f6b76;font-size:8.5pt;">'
                . s($str('preusecheck_' . $check . '_desc')) . '</span></td></tr>';
            foreach (tool_review::CHECKS[$check] as $key) {
                if (empty($facts[$key])) {
                    continue;
                }
                $f = $facts[$key];
                $value = nl2br(s((string) $f['value']));
                if ($f['ok'] === false) {
                    $value .= ' <span style="color:#a05a00;">(' . s($str('preusefactcheck')) . ')</span>';
                }
                if (!empty($f['items'])) {
                    $value .= '<br>' . implode('<br>', array_map(fn($i) => '&bull; ' . s((string) $i), $f['items']));
                }
                $rows .= '<tr><td width="32%" style="color:#5f6b76;">' . s((string) $f['label']) . '</td>'
                    . '<td width="68%">' . $value . '</td></tr>';
            }
            $rows .= '<tr><td width="32%"><strong>' . s($str('preuseresponse')) . '</strong></td><td width="68%"><strong>'
                . s($answer) . '</strong>' . ($c && trim((string) $c->notes) !== '' ? '<br>' . nl2br(s($c->notes)) : '')
                . ($c && (int) $c->userid ? '<br><span style="color:#5f6b76;font-size:8.5pt;">' . s($str('preuseansweredby', [
                    'name' => $this->person((int) $c->userid),
                    'when' => dates::datetime((int) $c->timemodified),
                ])) . '</span>' : '')
                . '</td></tr>';
            $html .= ($first ? '' : pdf_style::space(self::ITEM_GAP + 4))
                . '<table border="1" cellpadding="5" width="100%" nobr="true">' . $rows . '</table>';
            $first = false;
        }
        return $html;
    }

    /**
     * A validation's sampled judgements and the validators' judgement of each.
     *
     * @param stdClass $v
     * @return string
     */
    private function judgements_html(stdClass $v): string {
        global $DB;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $judgements = validation::get_judgements((int) $v->id);
        $html = $this->section($str('validationjudgements'));
        $items = validation::get_items($v);
        if (!$items) {
            return $html . $this->muted($str('vreportnone'));
        }
        $html .= '<table border="1" cellpadding="5" width="100%"><tr style="background-color:#e9ecef;font-weight:bold;">'
            . '<td width="5%">#</td>'
            . '<td width="17%">' . s(terms::get('learner')) . '</td>'
            . '<td width="20%">' . s($str('scheduleunit')) . '</td>'
            . '<td width="15%">' . s(terms::get('assessor')) . '</td>'
            . '<td width="12%">' . s($str('sampleresult')) . '</td>'
            . '<td width="13%">' . s($str('validationjudgement')) . '</td>'
            . '<td width="18%">' . s($str('validationnotes')) . '</td></tr>';
        $units = [];
        foreach ($items as $n => $item) {
            $units[$item->competencyid] ??= $DB->get_record('competency', ['id' => $item->competencyid], 'id, shortname, idnumber');
            $learner = \core_user::get_user($item->userid);
            $name = $this->redactlearners ? $str('vreportlearner', $n + 1) : ($learner ? fullname($learner) : '-');
            $course = (string) $DB->get_field('course', 'shortname', ['id' => $item->courseid]);
            $j = $judgements[(int) $item->id] ?? null;
            $html .= '<tr><td width="5%">' . ($n + 1) . '</td>'
                . '<td width="17%">' . s($name) . '</td>'
                . '<td width="20%">' . s($units[$item->competencyid] ? scope::unit_label($units[$item->competencyid]) : '')
                    . '<br><small>' . s(format_string($course)) . '</small></td>'
                . '<td width="15%">' . s($this->person((int) $item->assessorid)) . '</td>'
                . '<td width="12%">' . s((string) $item->result) . '<br><small>'
                    . s($item->judged ? dates::date((int) $item->judged) : '') . '</small></td>'
                . '<td width="13%">' . s($j && $j->judgement !== '' ? $str('validationjudgement_' . $j->judgement) : '-')
                    . ($j && (int) $j->userid ? '<br><small>' . s($this->person((int) $j->userid)) . ', '
                        . s(dates::date((int) $j->timemodified)) . '</small>' : '')
                    . '</td>'
                . '<td width="18%">' . nl2br(s($j ? (string) $j->notes : '')) . '</td></tr>';
        }
        return $html . '</table>';
    }

    /**
     * A section heading, with extra space above it.
     *
     * @param string $heading
     * @return string
     */
    private function section(string $heading): string {
        return pdf_style::space(self::SECTION_GAP) . '<h2>' . s($heading) . '</h2>';
    }

    /**
     * A two-column label and value table.
     *
     * @param array $rows label => value (plain text)
     * @return string
     */
    private function label_table(array $rows): string {
        $html = '<table border="1" cellpadding="5" width="100%">';
        foreach ($rows as $label => $value) {
            $html .= '<tr><td width="28%" style="background-color:#f2f4f7;"><strong>' . s((string) $label) . '</strong></td>'
                . '<td width="72%">' . s((string) $value) . '</td></tr>';
        }
        return $html . '</table>';
    }

    /**
     * Muted small text.
     *
     * @param string $text
     * @return string
     */
    private function muted(string $text): string {
        return '<p style="color:#5f6b76;font-size:8.5pt;">' . s($text) . '</p>';
    }

    /**
     * A person's name, or a dash.
     *
     * @param int $userid
     * @return string
     */
    private function person(int $userid): string {
        $user = $userid ? \core_user::get_user($userid) : null;
        return $user ? fullname($user) : '-';
    }
}
