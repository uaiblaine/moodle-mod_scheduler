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
 * Ajax source of the slot form's student autocomplete: searches the scheduler's students through mod_scheduler_studentid.
 *
 * The scheduler id is read from the "scheduler" attribute of the autocomplete's select element.
 *
 * @module     mod_scheduler/studentid
 * @copyright  2022 University of Glasgow
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define(['jquery', 'core/ajax', 'core/templates'], function($, Ajax, Templates) {

    return /** @alias module:mod_scheduler/studentid */ {

        /**
         * Turn the results of transport() into autocomplete options.
         *
         * @param {String} selector The selector of the autocomplete element.
         * @param {Array} results Users with their rendered label in _label.
         * @return {Array} Options with value (user id) and label.
         */
        processResults: function(selector, results) {
            var users = [];
            $.each(results, function(index, user) {
                users.push({
                    value: user.id,
                    label: user._label
                });
            });
            return users;
        },

        /**
         * Search the students matching the query and render the mod_scheduler/studentid label of each.
         *
         * @param {String} selector The selector of the autocomplete element.
         * @param {String} query The text typed so far.
         * @param {Function} success Receives the users, each with its rendered label in _label.
         * @param {Function} failure Receives the error.
         */
        transport: function(selector, query, success, failure) {
            var promise;
            var users;

            let scheduler = $(selector).attr('scheduler') || null;
            let groupids = $(selector).attr('groupids') || null;
            promise = Ajax.call([{
                methodname: 'mod_scheduler_studentid',
                args: {
                    query: query,
                    scheduler: scheduler,
                    groupids: groupids
                }
            }]);

            promise[0].then(function(results) {
                var promises = [];

                // Remember the results so the next step can apply the rendered labels.
                users = results;

                // Render the label.
                $.each(results, function(index, user) {
                    promises.push(Templates.render('mod_scheduler/studentid', user));
                });

                // Wait for all labels to render.
                return $.when.apply($.when, promises);
            }).then(function() {
                var i = 0;
                var labels = arguments;

                // Apply the label to the results.
                $.each(users, function(index, user) {
                    user._label = labels[i];
                    i++;
                });
                success(users);
                return;
            }).fail(failure);
        }

    };

});