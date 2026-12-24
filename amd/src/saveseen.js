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

import Notification from 'core/notification';
import {getString} from 'core/str';

export const SELECTORS = {CHECKBOXES: 'table#slotmanager form.studentselectform input.studentselect'};
export const MOD = {};

/** Milliseconds to wait: longer than the server waits for the activity's booking lock (booking::LOCK_TIMEOUT). */
export const TIMEOUT = 20000;

/**
 * Whether ajax.php stored the change. It answers "OK" as JSON; a refusal is an error object with the same HTTP status.
 *
 * @param {XMLHttpRequest} xhr The finished request.
 * @returns {Boolean}
 */
export const isSaved = (xhr) => {
    if (xhr.status < 200 || xhr.status >= 300) {
        return false;
    }
    try {
        return JSON.parse(xhr.responseText) === 'OK';
    } catch (e) {
        return false;
    }
};

/**
 * Save the "seen" status.
 *
 * @param {Number} cmid the coursemodule id
 * @param {Number} appid the id of the relevant appointment
 * @param {Boolean} newseen Whether the student attended.
 * @param {HTMLElement} spinner The spinner shown while saving; removed however the request ends.
 * @returns {Promise<String>} 'saved', 'refused' when nothing was stored, or 'unknown' when no answer says which.
 */
export const saveStatus = (cmid, appid, newseen, spinner) => new Promise((resolve) => {
    const url = M.cfg.wwwroot + '/mod/scheduler/ajax.php';
    const params = 'action=saveseen&id=' + cmid + '&appointmentid=' + appid + '&seen=' + newseen + '&sesskey=' + M.cfg.sesskey;
    const xhr = new XMLHttpRequest();
    const finish = (result) => {
        spinner.remove();
        resolve(result);
    };

    xhr.timeout = TIMEOUT;

    xhr.onloadstart = () => {
        spinner.style.visibility = 'visible';
    };

    xhr.onload = () => finish(isSaved(xhr) ? 'saved' : 'refused');

    // The request may have reached the server before the connection failed or the time ran out.
    xhr.onerror = () => finish('unknown');
    xhr.ontimeout = () => finish('unknown');

    xhr.open('POST', url, true);
    xhr.setRequestHeader('Content-type', 'application/x-www-form-urlencoded');
    xhr.send(params);
});

/**
 * Save each "seen" checkbox of the slot table when it changes, showing a spinner beside it meanwhile.
 *
 * A box takes no second click while its change is being saved, so the last one stored is the last one made. It is not
 * disabled for that, which would take the keyboard focus away from it.
 *
 * @param {Number} cmid The course module id.
 */
export const init = (cmid) => {
    document.querySelectorAll(SELECTORS.CHECKBOXES).forEach(function(box) {
        box.addEventListener('click', function(e) {
            if (box.getAttribute('aria-disabled') === 'true') {
                e.preventDefault();
            }
        });
        box.addEventListener('change', async function() {
            const newseen = box.checked;
            const div = document.createElement('div');
            div.classList.add('spinner-border', 'spinner-border-sm');
            box.closest('div').appendChild(div);

            box.setAttribute('aria-disabled', 'true');
            const result = await saveStatus(cmid, box.value, newseen, div);
            box.removeAttribute('aria-disabled');

            if (result === 'saved') {
                return;
            }
            if (result === 'refused') {
                box.checked = !newseen;
            }
            Notification.alert(
                getString('seennotsaved', 'mod_scheduler'),
                getString(result === 'refused' ? 'seennotsaved_desc' : 'seenunknown_desc', 'mod_scheduler')
            );
        });
    });
};
