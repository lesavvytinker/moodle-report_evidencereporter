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

namespace report_evidencereporter\form;

use report_evidencereporter\local\terms;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form: the parts every Evidence Reporter email shares (header, sign-off, footer, colour).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class email_site_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn($key, $a = null) => terms::str($key, $a);
        $mform->addElement('hidden', 'action', 'site');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement('static', 'placeholders', $str('emailplaceholders'), $this->_customdata['placeholders'] ?? '');
        $mform->addElement('textarea', 'header', $str('emailheader'), ['rows' => 3, 'cols' => 70]);
        $mform->setType('header', PARAM_RAW);
        $mform->addHelpButton('header', 'emailheader', 'report_evidencereporter');
        $mform->addElement('textarea', 'signoff', $str('emailsignoff'), ['rows' => 3, 'cols' => 70]);
        $mform->setType('signoff', PARAM_RAW);
        $mform->addHelpButton('signoff', 'emailsignoff', 'report_evidencereporter');
        $mform->addElement('textarea', 'footer', $str('emailfooter'), ['rows' => 3, 'cols' => 70]);
        $mform->setType('footer', PARAM_RAW);
        $mform->addHelpButton('footer', terms::help('emailfooter'), 'report_evidencereporter');
        $mform->addElement('text', 'colour', $str('emailcolour'), ['size' => 8]);
        $mform->setType('colour', PARAM_RAW);
        $mform->addHelpButton('colour', 'emailcolour', 'report_evidencereporter');
        $mform->addElement('advcheckbox', 'html', $str('emailhtml'), $str('emailhtml_label'));
        $this->add_action_buttons(false, $str('emailsavesite'));
    }

    /**
     * Validation: the colour is a hex colour, or blank.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $colour = trim((string) ($data['colour'] ?? ''));
        if ($colour !== '' && !preg_match('/^#[0-9a-f]{6}$/i', $colour)) {
            $errors['colour'] = get_string('emailcolourbad', 'report_evidencereporter');
        }
        foreach (['header', 'signoff', 'footer'] as $field) {
            if (\report_evidencereporter\local\email_templates::has_link((string) ($data[$field] ?? ''))) {
                $errors[$field] = get_string('emailnolinks', 'report_evidencereporter');
            }
        }
        return $errors;
    }
}
