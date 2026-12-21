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
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use stdClass;

/**
 * The review sheet as an Excel workbook for an external validator: Instructions, the Review (one row per check, with
 * the tool's facts locked and grey, Answer as a Yes / No / N/A list, the ID columns hidden) and a Sign-off. The
 * validator fills it in and sends it back as it is; {@see review_import} reads it (or a CSV of the same columns).
 *
 * @package    report_evidencereporter
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_workbook {
    /** @var string[] Sign-off fields, in order. */
    public const SIGNOFF = ['name', 'organisation', 'credentials', 'date', 'designed', 'delivered', 'confirm'];
    /** @var string[] Sign-off fields answered Yes or No. */
    public const YESNO = ['designed', 'delivered', 'confirm'];

    /**
     * The workbook, as the bytes of an .xlsx file.
     *
     * @param cm_info $cm
     * @param stdClass|null $validation A draft review whose answers so far fill it in
     * @return string
     */
    public static function build(cm_info $cm, ?stdClass $validation = null): string {
        $str = fn($key, $a = null) => get_string($key, 'report_evidencereporter', $a);
        $version = trim((string) tool_details::get((int) $cm->id)->toolversion);
        $course = $cm->get_course();
        $book = new Spreadsheet();
        $book->getProperties()->setTitle(review_sheet::filename($cm))->setCreator(branding::get_orgname() ?: 'Moodle');
        $grey = ['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF0F2']]];
        $head = ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '2F4A5F']]];

        // Instructions.
        $info = $book->getActiveSheet();
        $info->setTitle(self::sheetname('rbookinstructions'));
        $rows = [
            [$str('rbooktitle', $cm->get_formatted_name()), true],
            [branding::get_orgname(), false],
            ['', false],
            [$str('rbooktool') . ': ' . $cm->get_formatted_name() . ($version !== '' ? ' (' . $str('emaill_version', $version)
                . ')' : ''), false],
            [$str('rbookcourse') . ': ' . format_string($course->fullname), false],
            ['', false],
            [$str('rbookhowto'), true],
        ];
        foreach (explode("\n", $str('rbooksteps')) as $step) {
            $rows[] = [$step, false];
        }
        $rows[] = ['', false];
        $rows[] = [$str('rbookfiles'), false];
        foreach ($rows as $i => [$text, $bold]) {
            $info->setCellValueExplicit('A' . ($i + 1), $text, DataType::TYPE_STRING);
            $info->getStyle('A' . ($i + 1))->getFont()->setBold($bold)->setSize($i === 0 ? 16 : 11);
            $info->getStyle('A' . ($i + 1))->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        }
        $info->getColumnDimension('A')->setWidth(110);
        $info->getProtection()->setSheet(true);

        // Review.
        $review = $book->createSheet();
        $review->setTitle(self::sheetname('rbookreview'));
        $keys = array_keys(review_sheet::COLUMNS);
        $headings = array_values(review_sheet::headings());
        $letter = fn(int $i) => chr(ord('A') + $i);
        foreach ($headings as $i => $heading) {
            $review->setCellValueExplicit($letter($i) . '1', $heading, DataType::TYPE_STRING);
        }
        $last = $letter(count($keys) - 1);
        $review->getStyle('A1:' . $last . '1')->applyFromArray($head);
        $review->freezePane('C2');
        $widths = ['number' => 5, 'check' => 26, 'question' => 40, 'facts' => 60, 'answer' => 14, 'notes' => 40,
            'finding' => 40, 'action' => 40, 'checkid' => 12, 'toolid' => 10, 'toolversion' => 12];
        foreach ($keys as $i => $key) {
            $review->getColumnDimension($letter($i))->setWidth($widths[$key]);
        }
        $rowsdata = review_sheet::rows($cm, $validation);
        $answers = [$str('preuseresponse_yes'), $str('preuseresponse_no'), 'N/A'];
        foreach ($rowsdata as $n => $row) {
            $r = $n + 2;
            foreach ($keys as $i => $key) {
                $value = (string) $row[$key];
                if ($key === 'answer' && $value === $str('preuseresponse_na')) {
                    $value = 'N/A';
                }
                $review->setCellValueExplicit($letter($i) . $r, $value, DataType::TYPE_STRING);
            }
            $answer = array_search('answer', $keys, true);
            $validationrule = $review->getCell($letter($answer) . $r)->getDataValidation();
            $validationrule->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)
                ->setShowErrorMessage(true)->setErrorTitle($str('rsheetanswer'))->setError($str('rbookanswererror'))
                ->setFormula1('"' . implode(',', $answers) . '"');
        }
        $end = count($rowsdata) + 1;
        $review->getStyle('A2:' . $last . $end)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        // The validator types in Answer to Action needed; everything else is locked and grey.
        $first = $letter(array_search('answer', $keys, true));
        $lastedit = $letter(array_search('action', $keys, true));
        $review->getStyle('A2:' . $letter(array_search('facts', $keys, true)) . $end)->applyFromArray($grey);
        $review->getStyle($first . '2:' . $lastedit . $end)->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
        foreach (['checkid', 'toolid', 'toolversion'] as $hidden) {
            $review->getColumnDimension($letter(array_search($hidden, $keys, true)))->setVisible(false);
        }
        $review->getProtection()->setSheet(true)->setFormatRows(false)->setFormatColumns(false);

        // Sign-off.
        $sign = $book->createSheet();
        $sign->setTitle(self::sheetname('rbooksignoff'));
        $sign->setCellValueExplicit('A1', $str('rbooksignoffintro'), DataType::TYPE_STRING);
        $sign->mergeCells('A1:B1');
        $sign->getStyle('A1')->getAlignment()->setWrapText(true);
        $sign->getRowDimension(1)->setRowHeight(45);
        foreach (self::SIGNOFF as $i => $field) {
            $r = $i + 3;
            $sign->setCellValueExplicit('A' . $r, $str('rbooksign_' . $field), DataType::TYPE_STRING);
            $sign->getStyle('A' . $r)->applyFromArray($grey)->getAlignment()->setWrapText(true)
                ->setVertical(Alignment::VERTICAL_TOP);
            $sign->getStyle('B' . $r)->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
            if (in_array($field, self::YESNO, true)) {
                $sign->getCell('B' . $r)->getDataValidation()->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)
                    ->setShowDropDown(true)->setFormula1('"' . $str('preuseresponse_yes') . ',' . $str('preuseresponse_no') . '"');
            }
        }
        $sign->getColumnDimension('A')->setWidth(60);
        $sign->getColumnDimension('B')->setWidth(45);
        $sign->getProtection()->setSheet(true);

        $book->setActiveSheetIndex(0);
        $path = make_request_directory() . '/sheet.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);
        $book->disconnectWorksheets();
        return file_get_contents($path);
    }

    /**
     * The workbook's file name.
     *
     * @param cm_info $cm
     * @return string
     */
    public static function filename(cm_info $cm): string {
        return preg_replace('/\.csv$/', '.xlsx', review_sheet::filename($cm));
    }

    /**
     * Whether some content is an .xlsx file (a zip).
     *
     * @param string $content
     * @return bool
     */
    public static function is_workbook(string $content): bool {
        return strncmp($content, "PK\x03\x04", 4) === 0;
    }

    /**
     * Read a filled-in workbook: the Review sheet's rows (heading first) and the sign-off.
     *
     * @param string $content The .xlsx file's bytes
     * @return stdClass {lines: array[], signoff: string[] by field}, or lines [] when it can't be read
     */
    public static function read(string $content): stdClass {
        $result = (object) ['lines' => [], 'signoff' => []];
        $path = make_request_directory() . '/sheet.xlsx';
        file_put_contents($path, $content);
        try {
            $reader = IOFactory::createReader('Xlsx');
            $book = $reader->load($path);
        } catch (\Throwable $e) {
            return $result;
        }
        $checkid = \core_text::strtolower(get_string('rsheetcheckid', 'report_evidencereporter'));
        $signlabels = [];
        foreach (self::SIGNOFF as $field) {
            $signlabels[\core_text::strtolower(get_string('rbooksign_' . $field, 'report_evidencereporter'))] = $field;
        }
        foreach ($book->getWorksheetIterator() as $sheet) {
            $rows = [];
            foreach ($sheet->toArray('', false, true, false) as $row) {
                $rows[] = array_map(fn($v) => trim((string) $v), $row);
            }
            // The review: the sheet whose first row has the Check ID heading.
            if (!$result->lines && $rows && in_array($checkid, array_map(fn($v) => \core_text::strtolower($v), $rows[0]), true)) {
                $result->lines = $rows;
                continue;
            }
            // The sign-off: label, answer.
            foreach ($rows as $row) {
                $label = \core_text::strtolower($row[0] ?? '');
                if (isset($signlabels[$label]) && ($row[1] ?? '') !== '') {
                    $result->signoff[$signlabels[$label]] = $row[1];
                }
            }
        }
        $book->disconnectWorksheets();
        return $result;
    }

    /**
     * A worksheet title from a language string (Excel allows 31 characters and no : \ / ? * [ ]).
     *
     * @param string $key
     * @return string
     */
    private static function sheetname(string $key): string {
        return \core_text::substr(str_replace([':', '\\', '/', '?', '*', '[', ']'], '', get_string(
            $key,
            'report_evidencereporter'
        )), 0, 31);
    }
}
