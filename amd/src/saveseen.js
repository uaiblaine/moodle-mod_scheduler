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
 * Saves the "seen" (attended) checkboxes of the teacher's slot table through ajax.php as soon as they change.
 *
 * @module     mod_scheduler/saveseen
 * @copyright  2024 ISB Bayern
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

export const SELECTORS = {CHECKBOXES: 'table#slotmanager form.studentselectform input.studentselect'};
export const MOD = {};

/**
 * Save the "seen" status.
 *
 * @param {Number} cmid the coursemodule id
 * @param {Number} appid the id of the relevant appointment
 * @param {Boolean} newseen Whether the student attended.
 * @param {HTMLElement} spinner The spinner shown while saving; removed when the server answers or the network fails.
 */
export const saveStatus = (cmid, appid, newseen, spinner,) => {
    const url = M.cfg.wwwroot + '/mod/scheduler/ajax.php';
    const params = 'action=saveseen&id=' + cmid + '&appointmentid=' + appid + '&seen=' + newseen + '&sesskey=' + M.cfg.sesskey;
    const xhr = new XMLHttpRequest();

    // 5 seconds of timeout.
    xhr.timeout = 5000;

    xhr.onloadstart = () => {
        spinner.style.visibility = 'visible';
    };

    xhr.onload = () => {
        if (xhr.status >= 200 && xhr.status < 300) {
            setTimeout(() => {
                spinner.style.visibility = 'hidden';
                const parent = spinner.parentNode;
                parent.removeChild(spinner);

            }, 250);
        } else {
            const msg = {
                name: xhr.status + ' ' + xhr.statusText,
                message: xhr.responseText
            };
            spinner.style.visibility = 'hidden';
            const parent = spinner.parentNode;
            parent.removeChild(spinner);
            throw new Error(JSON.stringify(msg));
        }
    };

    xhr.onerror = () => {
        spinner.style.visibility = 'hidden';
        const parent = spinner.parentNode;
        parent.removeChild(spinner);
        throw new Error('Network request failed');
    };

    xhr.open('POST', url, true);
    xhr.setRequestHeader('Content-type', 'application/x-www-form-urlencoded');
    xhr.send(params);
};

/**
 * Save each "seen" checkbox of the slot table when it changes, showing a spinner beside it meanwhile.
 *
 * @param {Number} cmid The course module id.
 */
export const init = (cmid) => {
    document.querySelectorAll(SELECTORS.CHECKBOXES).forEach(function(box) {
        box.addEventListener('change', function() {
            var div = document.createElement('div');
            var span = document.createElement('span');
            div.classList.add('spinner-border', 'spinner-border-sm');
            span.classList.add('sr-only');
            div.appendChild(span);
            box.closest('div').appendChild(div);
            saveStatus(cmid, box.value, box.checked, div);
        });
    });
};
