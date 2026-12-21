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
 * Observation sessions: every tap is saved straight away, one request after another, so marks arrive in the order
 * they were made. A failed save is shown on the cell and in the status line, so nothing is lost silently.
 *
 * @copyright  2026 Daniel Maloney
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
(function() {
    'use strict';

    var init = function() {
        var root = document.querySelector('.er-observe');
        if (!root || root.dataset.ready) {
            return;
        }
        root.dataset.ready = '1';
        var config = JSON.parse(root.dataset.config || '{}');
        // On a phone, with no layout chosen yet, start with one item at a time.
        if (config.layoutauto && window.innerWidth < 768 && root.querySelector('.er-obs-grid') && config.itemurl) {
            window.location.replace(config.itemurl);
            return;
        }
        var itemSelect = root.querySelector('.er-obs-itemselect');
        if (itemSelect) {
            itemSelect.addEventListener('change', function() {
                itemSelect.form.submit();
            });
        }
        var str = config.strings || {};
        var status = root.querySelector('.er-obs-status');
        var panel = root.querySelector('.er-obs-commentpanel');
        var panelTarget = null;
        var chain = Promise.resolve();
        var statusTimer = null;

        var setStatus = function(text, failed) {
            if (!status) {
                return;
            }
            status.textContent = text;
            status.classList.toggle('text-danger', !!failed);
            status.classList.toggle('text-success', !failed);
            clearTimeout(statusTimer);
            if (!failed) {
                statusTimer = setTimeout(function() {
                    status.textContent = '';
                }, 2000);
            }
        };

        var post = function(params) {
            var body = new FormData();
            body.append('sesskey', config.sesskey);
            body.append('session', config.session);
            Object.keys(params).forEach(function(key) {
                body.append(key, params[key]);
            });
            return fetch(config.url, {method: 'POST', body: body, credentials: 'same-origin'})
                .then(function(response) {
                    if (!response.ok) {
                        throw new Error(response.statusText);
                    }
                    return response.json();
                })
                .then(function(data) {
                    if (!data || data.error) {
                        throw new Error((data && data.error) || str.failed);
                    }
                    return data;
                });
        };

        // Requests go one at a time, in order.
        var send = function(params, element) {
            if (element) {
                element.classList.add('er-obs-pending');
            }
            var request = chain.then(function() {
                return post(params);
            }).then(function(data) {
                apply(data);
                setStatus(str.saved, false);
                if (element) {
                    element.classList.remove('er-obs-pending', 'er-obs-error');
                }
                return data;
            }).catch(function(e) {
                setStatus(str.failed + (e && e.message && e.message !== str.failed ? ' (' + e.message + ')' : ''), true);
                if (element) {
                    element.classList.remove('er-obs-pending');
                    element.classList.add('er-obs-error');
                }
                throw e;
            });
            chain = request.catch(function() {
                return null;
            });
            return request;
        };

        var selector = function(action, userid, itemid) {
            return '[data-action="' + action + '"][data-userid="' + userid + '"]'
                + (itemid ? '[data-itemid="' + itemid + '"]' : '');
        };

        var applyCell = function(cell) {
            var yes = cell.mark === 1;
            var no = cell.mark === 2;
            var earlier = cell.mark === 0 && cell.checklist === 1;
            root.querySelectorAll(selector('cell', cell.userid, cell.itemid)).forEach(function(button) {
                button.dataset.mark = cell.mark;
                button.classList.toggle('er-obs-yes', yes);
                button.classList.toggle('er-obs-no', no);
                button.classList.toggle('er-obs-earlier', earlier);
                var symbol = button.querySelector('.er-obs-symbol');
                if (symbol) {
                    symbol.textContent = yes || earlier ? '✓' : (no ? '✗' : '');
                }
                button.title = yes ? str.yes : (no ? str.no : (earlier ? str.earlier : str.none));
            });
            root.querySelectorAll(selector('comment', cell.userid, cell.itemid)).forEach(function(button) {
                button.dataset.comment = cell.comment;
                button.classList.toggle('er-obs-hascomment', cell.comment !== '');
            });
            root.querySelectorAll(selector('set', cell.userid, cell.itemid)).forEach(function(button) {
                var on = parseInt(button.dataset.mark, 10) === cell.mark;
                button.classList.toggle('active', on);
                button.setAttribute('aria-pressed', on ? 'true' : 'false');
                var item = button.closest('.er-obs-singleitem');
                if (item) {
                    item.classList.toggle('er-obs-singleyes', yes);
                    item.classList.toggle('er-obs-singleno', no);
                }
            });
        };

        var apply = function(data) {
            (data.cells || []).forEach(applyCell);
            (data.learners || []).forEach(function(learner) {
                root.querySelectorAll(selector('absent', learner.userid)).forEach(function(box) {
                    box.checked = learner.absent;
                });
                root.querySelectorAll('[data-absentfor="' + learner.userid + '"]').forEach(function(element) {
                    element.classList.toggle('er-obs-absent', learner.absent);
                });
                root.querySelectorAll(selector('overall', learner.userid)).forEach(function(button) {
                    button.dataset.comment = learner.comment;
                    button.classList.toggle('er-obs-hascomment', learner.comment !== '');
                });
            });
        };

        var openPanel = function(button, kind) {
            if (!panel) {
                return;
            }
            panelTarget = {kind: kind, button: button, userid: button.dataset.userid, itemid: button.dataset.itemid || 0};
            var label = panel.querySelector('.er-obs-commentlabel');
            var who = button.dataset.learner || '';
            label.textContent = (kind === 'overall' ? str.overallfor : str.commentfor)
                .replace('{learner}', who).replace('{item}', button.dataset.name || '');
            var text = panel.querySelector('textarea');
            text.value = button.dataset.comment || '';
            panel.hidden = false;
            text.focus();
        };

        root.addEventListener('click', function(e) {
            var button = e.target.closest('[data-action]');
            if (!button || button.disabled || !root.contains(button)) {
                return;
            }
            var action = button.dataset.action;
            if (action === 'cell') {
                send({action: 'cell', userid: button.dataset.userid, itemid: button.dataset.itemid}, button)
                    .catch(function() {
                        return null;
                    });
            } else if (action === 'set') {
                var mark = button.classList.contains('active') ? 0 : button.dataset.mark;
                send({action: 'set', userid: button.dataset.userid, itemid: button.dataset.itemid, mark: mark}, button)
                    .catch(function() {
                        return null;
                    });
            } else if (action === 'item') {
                send({action: 'item', itemid: button.dataset.itemid}, button).catch(function() {
                    return null;
                });
            } else if (action === 'learner') {
                send({action: 'learner', userid: button.dataset.userid}, button).catch(function() {
                    return null;
                });
            } else if (action === 'comment' || action === 'overall') {
                openPanel(button, action);
            } else if (action === 'commentsave' && panelTarget) {
                var target = panelTarget;
                var text = panel.querySelector('textarea').value;
                send({action: target.kind, userid: target.userid, itemid: target.itemid, text: text}, target.button)
                    .then(function() {
                        target.button.dataset.comment = text.trim();
                        target.button.classList.toggle('er-obs-hascomment', text.trim() !== '');
                        panel.hidden = true;
                        panelTarget = null;
                        return null;
                    })
                    .catch(function() {
                        return null;
                    });
            } else if (action === 'commentcancel') {
                panel.hidden = true;
                panelTarget = null;
            }
        });

        root.addEventListener('change', function(e) {
            var box = e.target.closest('[data-action="absent"]');
            if (box) {
                send({action: 'absent', userid: box.dataset.userid, absent: box.checked ? 1 : 0}, box).catch(function() {
                    box.checked = !box.checked;
                });
            }
        });

        // Comments in the one-learner view save when you stop typing, and when you leave the box.
        var timers = {};
        var saveText = function(area) {
            clearTimeout(timers[area.id]);
            if (area.dataset.saved === area.value) {
                return;
            }
            var value = area.value;
            var params = area.dataset.action === 'overalltext'
                ? {action: 'overall', userid: area.dataset.userid, text: value}
                : {action: 'comment', userid: area.dataset.userid, itemid: area.dataset.itemid, text: value};
            send(params, area).then(function() {
                area.dataset.saved = value;
                return null;
            }).catch(function() {
                return null;
            });
        };
        root.querySelectorAll('textarea[data-action="itemcomment"], textarea[data-action="overalltext"]').forEach(
            function(area) {
                area.dataset.saved = area.value;
                area.addEventListener('input', function() {
                    clearTimeout(timers[area.id]);
                    timers[area.id] = setTimeout(function() {
                        saveText(area);
                    }, 1500);
                });
                area.addEventListener('blur', function() {
                    saveText(area);
                });
            }
        );
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
