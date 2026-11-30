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
 * Expands and collapses a slot's student list ({@see mod_scheduler_renderer::render_scheduler_student_list()}).
 *
 * The toggle button has the given id and the list the same id prefixed with "list".
 *
 * @module     mod_scheduler/studentlist
 * @copyright  2024 ISB Bayern
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

export const CSS = {
    EXPANDED: 'expanded',
    COLLAPSED: 'collapsed',
};

/**
 * Show or hide the list and update the toggle's aria-expanded and icon.
 *
 * @param {String} id Id of the toggle button.
 * @param {Boolean} expanded Whether to show the list.
 */
export const setState = (id, expanded) => {
    const toggle = document.getElementById(id);
    const content = document.getElementById('list' + id);
    if (!toggle || !content) {
        return;
    }
    const image = toggle.querySelector('img');
    if (expanded) {
        content.classList.remove(CSS.COLLAPSED);
        content.classList.add(CSS.EXPANDED);
        toggle.setAttribute('aria-expanded', 'true');
        if (image) {
            image.src = M.util.image_url('t/expanded');
        }
    } else {
        content.classList.remove(CSS.EXPANDED);
        content.classList.add(CSS.COLLAPSED);
        toggle.setAttribute('aria-expanded', 'false');
        if (image) {
            image.src = M.util.image_url('t/collapsed');
        }
    }
};

/**
 * Flip the list between shown and hidden.
 *
 * @param {String} id Id of the toggle button.
 */
export const toggleState = (id) => {
    const content = document.getElementById('list' + id);
    if (!content) {
        return;
    }
    const isVisible = content.classList.contains(CSS.EXPANDED);
    setState(id, !isVisible);
};

/**
 * Apply the initial state and make the toggle button flip it.
 *
 * @param {String} toggleid Id of the toggle button.
 * @param {Boolean} expanded Whether the list starts shown.
 */
export const init = (toggleid, expanded) => {
    const toggle = document.getElementById(toggleid);
    const content = document.getElementById('list' + toggleid);
    if (!toggle || !content) {
        return;
    }
    setState(toggleid, expanded);
    toggle.addEventListener('click', () => {
        toggleState(toggleid);
    });
};
