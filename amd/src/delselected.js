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
 * Points the "delete selected slots" link of the teacher's slot table at the ticked slots.
 *
 * @module     mod_scheduler/delselected
 * @copyright  2024 ISB Bayern
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Selectors used by the module.
 */
export const SELECTORS = {
    DELACTION: 'div.commandbar a#delselected',
    SELECTBOX: 'table#slotmanager input.slotselect.form-check-input.mt-0',
};

/**
 * Add event listener to the delete link.
 *
 * @param {String} baseurl URL of the deleteslots action; the selected slot ids are appended as "&items=1,2,3".
 */
export const init = (baseurl) => {
    let link = document.querySelector(SELECTORS.DELACTION);
    if (link !== null) {
        link.addEventListener('click', function() {
            collectSelection(link, baseurl);
        });
    }
};

/**
 * Set the link's href to the base URL plus the comma-separated ids of the ticked slot checkboxes.
 *
 * @param {HTMLElement} link The delete link.
 * @param {String} baseurl URL of the deleteslots action.
 */
export const collectSelection = (link, baseurl) => {
    let sellist = '';
    document.querySelectorAll(SELECTORS.SELECTBOX).forEach(function(box) {
        if (box.checked) {
            if (sellist.length > 0) {
                sellist += ',';
            }
            sellist += box.getAttribute('value');
        }
    });
    link.setAttribute('href', baseurl + '&items=' + sellist);
};
