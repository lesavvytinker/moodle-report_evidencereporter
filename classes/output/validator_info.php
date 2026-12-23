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

namespace report_evidencereporter\output;

use report_evidencereporter\local\credentials;
use report_evidencereporter\local\dates;
use report_evidencereporter\local\terms;
use report_evidencereporter\local\validation;

/**
 * What a compliance manager needs to know before choosing a validator: their credentials, whether their currency is up to
 * date, and any part they had in what's being validated.
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validator_info {
    /**
     * Their currency today, as a badge.
     *
     * @param int $userid
     * @return string HTML, '' when no currency date is set up (or this viewer can't see it)
     */
    public static function currency_badge(int $userid): string {
        $status = credentials::status($userid, time());
        if ($status === null) {
            return '';
        }
        $classes = [
            credentials::CURRENT => 'badge bg-success text-white',
            credentials::LAPSED => 'badge bg-danger text-white',
            credentials::MISSING => 'badge bg-warning text-dark',
        ];
        $due = credentials::due($userid);
        $text = get_string('validatorcurrency_' . $status, 'report_evidencereporter', $due ? dates::date($due) : '');
        return \html_writer::span(s($text), $classes[$status]);
    }

    /**
     * The panel shown beside the box once someone's chosen.
     *
     * @param \stdClass $validation
     * @param \stdClass $user
     * @return string HTML
     */
    public static function html(\stdClass $validation, \stdClass $user): string {
        $userid = (int) $user->id;
        $badge = self::currency_badge($userid);
        $html = \html_writer::div(
            $badge !== '' ? $badge : s(get_string('validatorcurrency_none', 'report_evidencereporter')),
            'mb-1'
        );
        $values = credentials::values($userid);
        foreach ($values as $label => $value) {
            $html .= \html_writer::div(\html_writer::tag('strong', s($label) . ':') . ' ' . s($value));
        }
        if (!$values) {
            $html .= \html_writer::div(s(terms::str('validatornocredentials')), 'text-muted');
        }
        foreach (validation::involvement_text(validation::involvement($validation, $userid), fullname($user)) as $line) {
            $html .= \html_writer::div(s($line), 'text-danger mt-1');
        }
        return $html;
    }
}
