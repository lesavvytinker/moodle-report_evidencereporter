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

/**
 * Competencies show their full wording from the description.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \report_evidencereporter\local\wording
 */
#[\PHPUnit\Framework\Attributes\CoversClass(wording::class)]
final class wording_test extends \advanced_testcase {
    /**
     * What's shown for a title and a description.
     *
     * @dataProvider wording_provider
     * @param string $title
     * @param string $description
     * @param string $expected
     * @param int $parentid 0 for a unit
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('wording_provider')]
    public function test_full(string $title, string $description, string $expected, int $parentid = 5): void {
        $this->resetAfterTest();
        $competency = (object) ['shortname' => $title, 'description' => $description, 'descriptionformat' => FORMAT_HTML,
            'parentid' => $parentid];
        $this->assertSame($expected, wording::full($competency, \context_system::instance()));
    }

    /**
     * Titles, descriptions and what should be shown.
     *
     * @return array
     */
    public static function wording_provider(): array {
        return [
            'Cut-off title, number written differently' => ['1.2 Navigate the roles of key agencies to…',
                '<p>PC 1.2: Navigate the roles of key agencies to undertake work tasks.</p>',
                'PC 1.2: Navigate the roles of key agencies to undertake work tasks.'],
            'Element' => ['E1 Prepare', '<p>Element 1: Prepare for assessment</p>', 'Element 1: Prepare for assessment'],
            'Number missing from the description' => ['1.2 Navigate the roles...', '<p>Navigate the roles of agencies</p>',
                '1.2 Navigate the roles of agencies'],
            'Longer number is not the same number' => ['1.2 Navigate', '1.20 kg loads', '1.2 1.20 kg loads'],
            'Same number in the wording is not the code' => ['PE3 Work…', 'Work with 3 people', 'PE3 Work with 3 people'],
            'Same code' => ['PE1 Produce…', '<p>PE1 Produce layouts</p>', 'PE1 Produce layouts'],
            'No number' => ['Critical…', '<p>Critical thinking</p>', 'Critical thinking'],
            'No description' => ['1.3 Seek advice…', '<p>&nbsp;</p>', '1.3 Seek advice…'],
            'Special characters' => ['KE1 Law', '<p>KE1: Law &amp; ethics &lt; 5&nbsp;years</p>', 'KE1: Law & ethics < 5 years'],
            'List' => ['KE2 Agencies', '<p>KE2: Agencies:</p><ul><li>police</li><li>health</li></ul>',
                'KE2: Agencies: • police • health'],
            'Unit keeps its title' => ['CHCPRT027 Work', '<p>This unit describes the skills needed.</p>', 'CHCPRT027 Work', 0],
            'Unit with a cut-off title' => ['Work with…', '<p>Work with families</p>', 'Work with families', 0],
        ];
    }

    /**
     * A parent and its sub-points, worded the way a framework built from training.gov.au often is.
     *
     * @param string $list The parent's list
     * @return \stdClass[] Competency records by ID number
     */
    private function subpoints(string $list = 'mental health; homelessness; and poverty'): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $cgen = $this->getDataGenerator()->get_plugin_generator('core_competency');
        $fw = $cgen->create_framework();
        $make = fn($idnumber, $description, $parent) => $DB->get_record('competency', ['id' => $cgen->create_competency([
            'competencyframeworkid' => $fw->get('id'), 'idnumber' => $idnumber, 'shortname' => $idnumber . ' Title…',
            'description' => $description, 'descriptionformat' => FORMAT_HTML, 'parentid' => $parent])->get('id')]);
        $c = ['U' => $make('U', '', 0)];
        $c['KE3'] = $make('KE3', '<p>KE3: needs (and issues) affecting clients, including: ' . $list . '</p>', $c['U']->id);
        foreach (['mental health', 'homelessness', 'poverty'] as $i => $point) {
            $code = 'KE3.' . ($i + 1);
            $c[$code] = $make($code, "<p>$code: $point (needs (and issues) affecting clients, including:)</p>", $c['KE3']->id);
        }
        return $c;
    }

    /**
     * Shown together, sub-points leave out their parent's wording and the parent refers to them.
     */
    public function test_listed(): void {
        $c = $this->subpoints();
        $listed = fn(array $records) => array_values(wording::listed($records, \context_system::instance(), '(see)'));
        $this->assertSame(['U Title…', 'KE3: needs (and issues) affecting clients, including: (see)', 'KE3.1: mental health',
            'KE3.2: homelessness', 'KE3.3: poverty'], $listed($c));
        // One of the sub-points isn't shown: the parent keeps its list.
        $this->assertSame(['KE3: needs (and issues) affecting clients, including: mental health; homelessness; and poverty',
            'KE3.1: mental health'], $listed([$c['KE3'], $c['KE3.1']]));
        // The parent isn't shown: the sub-point keeps its wording.
        $this->assertSame(['KE3.1: mental health (needs (and issues) affecting clients, including:)'], $listed([$c['KE3.1']]));
    }

    /**
     * Wording that isn't repeated anywhere else always stays.
     */
    public function test_listed_keeps_other_wording(): void {
        $c = $this->subpoints('mental health; homelessness; poverty; and disability');
        $c['KE3.2']->description = 'KE3.2: homelessness (at least two causes)';
        $listed = array_values(wording::listed($c, \context_system::instance(), '(see)'));
        $this->assertStringEndsWith('poverty; and disability', $listed[1]);
        $this->assertSame('KE3.2: homelessness (at least two causes)', $listed[3]);
    }
}
