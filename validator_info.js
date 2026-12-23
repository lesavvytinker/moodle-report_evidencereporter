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
 * Add validator form: once someone's chosen, shows their credentials, currency and any part in the sample beside the box.
 *
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
(function() {
    'use strict';

    var init = function() {
        var panel = document.querySelector('[data-region="er-validatorinfo"]');
        var form = panel ? panel.closest('form') : null;
        var select = form ? form.querySelector('select[name="userid"]') : null;
        if (!select) {
            return;
        }
        // In the form row's own columns: on the right of the box, or underneath on a narrow screen.
        var element = select.closest('.felement');
        element.classList.remove('col-md-9');
        element.classList.add('col-md-5');
        panel.classList.add('col-md-4');
        element.parentNode.appendChild(panel);
        var shown = '';
        var update = function() {
            var userid = select.value;
            if (userid === shown) {
                return;
            }
            shown = userid;
            panel.hidden = true;
            panel.innerHTML = '';
            if (!parseInt(userid, 10)) {
                return;
            }
            var url = panel.dataset.url + '?id=' + encodeURIComponent(form.querySelector('[name="id"]').value) +
                '&userid=' + encodeURIComponent(userid) + '&sesskey=' + encodeURIComponent(M.cfg.sesskey);
            window.fetch(url, {credentials: 'same-origin'}).then(function(response) {
                return response.json();
            }).then(function(data) {
                // Someone else may have been chosen while this was on its way.
                if (data.html && shown === userid) {
                    panel.innerHTML = data.html;
                    panel.hidden = false;
                }
                return data;
            }).catch(function() {
                shown = '';
            });
        };
        select.addEventListener('change', update);
        // The autocomplete changes the list behind the scenes, without always saying so.
        new MutationObserver(update).observe(select, {childList: true, subtree: true, attributes: true});
        update();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
