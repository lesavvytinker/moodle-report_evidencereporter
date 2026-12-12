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

declare(strict_types=1);

namespace report_evidencereporter\local;

#[\PHPUnit\Framework\Attributes\CoversClass(credit_transfer::class)]
/**
 * Tests for credit transfer and RPL not granted in the SMS outcomes.
 *
 * @package    report_evidencereporter
 * @category   test
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\credit_transfer
 * @covers     \report_evidencereporter\local\sms_export
 */
final class credit_transfer_test extends \advanced_testcase {
    /**
     * Two units (each with a criterion) in a training course and an RPL course, and a learner in both.
     *
     * @return \stdClass
     */
    private function setup_data(): \stdClass {
        $this->resetAfterTest();
        $this->setAdminUser();
        sms_export::reset_cache();
        set_config('enabled', 1, 'core_competency');
        set_config('smsrplcourses', 'RPL', 'report_evidencereporter');
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $scale = $gen->create_scale(['scale' => 'Not yet competent,Competent']);
        $config = json_encode([['scaleid' => $scale->id], ['id' => 2, 'scaledefault' => 1, 'proficient' => 1]]);
        $fw = $cgen->create_framework(['scaleid' => $scale->id, 'scaleconfiguration' => $config]);
        $d = new \stdClass();
        $d->units = [];
        foreach (['CHCCCS007', 'CHCLEG001'] as $code) {
            $d->units[$code] = (int) $cgen->create_competency(['competencyframeworkid' => $fw->get('id'),
                'idnumber' => $code])->get('id');
            $cgen->create_competency(['competencyframeworkid' => $fw->get('id'), 'idnumber' => $code . '.1',
                'parentid' => $d->units[$code]]);
        }
        $d->course = $gen->create_course(['shortname' => 'CHC T1']);
        $d->rplcourse = $gen->create_course(['shortname' => 'RPL CHC T1']);
        foreach ([$d->course, $d->rplcourse] as $course) {
            foreach ($d->units as $unitid) {
                $cgen->create_course_competency(['courseid' => $course->id, 'competencyid' => $unitid]);
            }
        }
        $d->learner = $gen->create_and_enrol($d->course, 'student', ['idnumber' => 'S001']);
        $gen->enrol_user($d->learner->id, $d->rplcourse->id, 'student');
        sms_export::reset_cache();
        return $d;
    }

    /**
     * The learner's outcome for a unit in a course, as Unit results for SMS works it out.
     *
     * @param \stdClass $d
     * @param int $courseid
     * @param string $code
     * @return string
     */
    private function outcome(\stdClass $d, int $courseid, string $code): string {
        global $DB;
        return (string) $DB->get_field_sql(
            "SELECT " . sms_export::outcome_sql('ucc') . "
               FROM {competency_usercompcourse} ucc
              WHERE ucc.userid = :userid AND ucc.courseid = :courseid AND ucc.competencyid = :competencyid",
            ['userid' => $d->learner->id, 'courseid' => $courseid, 'competencyid' => $d->units[$code]]
        );
    }

    /**
     * A credit transfer rates the unit Competent, with the details as the note, and is reported as 60.
     */
    public function test_grant(): void {
        global $DB;
        $d = $this->setup_data();
        $achieved = mktime(0, 0, 0, 6, 30, 2025);
        $id = credit_transfer::grant((int) $d->course->id, (int) $d->learner->id, $d->units['CHCCCS007'], [
            'issuer' => '90123 Example Training',
            'achieved' => $achieved,
            'verified' => 'usi',
            'note' => 'Same unit, current version.',
        ]);
        $record = credit_transfer::get((int) $d->learner->id, $d->units['CHCCCS007']);
        $this->assertEquals($id, $record->id);
        $ucc = \core_competency\api::get_user_competency_in_course($d->course->id, $d->learner->id, $d->units['CHCCCS007']);
        $this->assertEquals(1, $ucc->get('proficiency'));
        $note = $DB->get_field_sql(
            "SELECT e.note FROM {competency_evidence} e
                                      JOIN {competency_usercomp} uc ON uc.id = e.usercompetencyid
                                     WHERE uc.userid = ? AND uc.competencyid = ? AND e.note IS NOT NULL",
            [$d->learner->id, $d->units['CHCCCS007']],
            IGNORE_MULTIPLE
        );
        $this->assertStringContainsString('90123 Example Training', $note);
        $this->assertStringContainsString(get_string('ctverified_usi', 'report_evidencereporter'), $note);

        $this->assertSame('credit', $this->outcome($d, (int) $d->course->id, 'CHCCCS007'));
        $this->assertSame('60', sms_export::code('credit', sms_export::STANDARD_AVETMISS));
        $this->assertSame(
            get_string('vetisreason_credittransfer', 'report_evidencereporter'),
            sms_export::code('credit', sms_export::STANDARD_VETIS)
        );
        $this->assertSame(
            get_string('vetisstatus_concluded', 'report_evidencereporter'),
            sms_export::vetis_status('credit', true)
        );
        $this->assertSame(
            get_string('vetisassessment_notapplicable', 'report_evidencereporter'),
            sms_export::vetis_assessment_type(false, 'credit')
        );

        // Recording it again updates the record rather than adding one.
        credit_transfer::grant(
            (int) $d->course->id,
            (int) $d->learner->id,
            $d->units['CHCCCS007'],
            ['issuer' => '90123', 'verified' => 'statement']
        );
        $this->assertCount(1, credit_transfer::for_course((int) $d->course->id));
        $this->assertSame('statement', credit_transfer::get((int) $d->learner->id, $d->units['CHCCCS007'])->verified);

        // Removed: the rating stays, reported as an ordinary Competent.
        credit_transfer::remove($id);
        $this->assertNull(credit_transfer::get((int) $d->learner->id, $d->units['CHCCCS007']));
        $this->assertSame('competent', $this->outcome($d, (int) $d->course->id, 'CHCCCS007'));
    }

    /**
     * A credit transfer shows on the learner's evidence summary.
     */
    public function test_summary(): void {
        $d = $this->setup_data();
        credit_transfer::grant(
            (int) $d->course->id,
            (int) $d->learner->id,
            $d->units['CHCLEG001'],
            ['issuer' => '90123 Example Training', 'verified' => 'usi']
        );
        $frameworks = summary::get_frameworks((int) $d->learner->id);
        $summary = summary::build((int) $d->learner->id, scope::for_framework(
            (int) $d->learner->id,
            (int) array_key_first($frameworks)
        ));
        $found = array_values(array_filter($summary->competencies, fn($c) => (int) $c->id === $d->units['CHCLEG001']));
        $this->assertStringContainsString('90123 Example Training', $found[0]->credittransfer);
        $other = array_values(array_filter($summary->competencies, fn($c) => (int) $c->id === $d->units['CHCCCS007']));
        $this->assertSame('', $other[0]->credittransfer);
    }

    /**
     * Not competent in an RPL course is RPL not granted (52); competent there is RPL granted (51); not competent in a
     * training course stays 30.
     */
    public function test_rpl_not_granted(): void {
        $d = $this->setup_data();
        \core_competency\api::grade_competency_in_course($d->rplcourse, $d->learner->id, $d->units['CHCCCS007'], 1);
        \core_competency\api::grade_competency_in_course($d->rplcourse, $d->learner->id, $d->units['CHCLEG001'], 2);
        \core_competency\api::grade_competency_in_course($d->course, $d->learner->id, $d->units['CHCCCS007'], 1);
        $this->assertSame('rplnotgranted', $this->outcome($d, (int) $d->rplcourse->id, 'CHCCCS007'));
        $this->assertSame('rpl', $this->outcome($d, (int) $d->rplcourse->id, 'CHCLEG001'));
        $this->assertSame('notyet', $this->outcome($d, (int) $d->course->id, 'CHCCCS007'));
        $this->assertSame('52', sms_export::code('rplnotgranted', sms_export::STANDARD_AVETMISS));
        $this->assertSame(
            get_string('vetisreason_unsuccessful', 'report_evidencereporter'),
            sms_export::code('rplnotgranted', sms_export::STANDARD_VETIS)
        );
        $this->assertSame(
            get_string('smsoutcome_rplnotgranted', 'report_evidencereporter'),
            sms_export::label('rplnotgranted')
        );
    }

    /**
     * Only units the course delivers can be credited.
     */
    public function test_not_a_unit(): void {
        $d = $this->setup_data();
        $this->expectException(\moodle_exception::class);
        credit_transfer::grant((int) $d->course->id, (int) $d->learner->id, 999999, ['issuer' => 'x']);
    }
}
