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
 * Assessment tool details: hides the note about example text once none of the boxes has any.
 *
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
(function() {
    'use strict';

    var init = function() {
        var note = document.querySelector('[data-region="er-toolexamples"]');
        var form = note ? note.closest('form') : null;
        if (!form) {
            return;
        }
        var row = note.closest('.fitem') || note;
        var boxes = JSON.parse(note.dataset.fields).map(function(name) {
            return form.querySelector('textarea[name="' + name + '"]');
        }).filter(Boolean);
        var update = function() {
            // Not the hidden attribute: the row's own flex display would override it.
            row.classList.toggle('d-none', !boxes.some(function(box) {
                return box.value.trim().indexOf(note.dataset.marker) === 0;
            }));
        };
        boxes.forEach(function(box) {
            box.addEventListener('input', update);
        });
        update();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
