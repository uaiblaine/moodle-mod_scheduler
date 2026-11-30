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

/**
 * This is the external API for this component.
 *
 * @package    mod_scheduler
 * @copyright  2022 University of Glasgow
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_scheduler\local\teacher\rules;
use mod_scheduler\model\scheduler;
use mod_scheduler\permission\scheduler_permissions;

/**
 * This is the external API for this component.
 *
 * @copyright  2022 University of Glasgow
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class external extends external_api {
    /**
     * Describes the parameters of studentid().
     *
     * @return external_function_parameters
     */
    public static function studentid_parameters() {
        return new external_function_parameters([
            'query' => new external_value(PARAM_TEXT, 'The search query', VALUE_REQUIRED),
            'scheduler' => new external_value(PARAM_INT, 'The scheduler id', VALUE_REQUIRED),
            'groupids' => new external_value(PARAM_INT, 'A group to narrow the search to; 0 or null for all', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Search the students the caller may schedule in a slot whose full name contains the query (case-insensitive).
     *
     * Backs the student autocomplete of the slot form (mod_scheduler/studentid), so it asks what the slot
     * pages ask: the caller edits at least their own slots of this scheduler. The context comes from the
     * scheduler row. The students are those {@see rules::get_schedulable_students()} lists, the same list the
     * slot form's save accepts; a posted group only narrows that list to its members, and must be a group of
     * the scheduler's course and, in separate groups without accessallgroups, one of the caller's groups.
     *
     * @param string $query The search query.
     * @param int $scheduler The scheduler id.
     * @param int|null $groupids One group id to narrow the search to, 0 or null for no narrowing.
     * @return array List of ['id' => user id, 'fullname' => full name].
     * @throws \moodle_exception nopermissions when the caller may not edit slots, invalidgroupid for a foreign group or
     *         one outside the caller's groups
     * @throws \dml_exception
     * @throws \invalid_parameter_exception
     * @throws \restricted_context_exception
     * @throws \require_login_exception
     */
    public static function studentid($query, $scheduler, $groupids = 0) {
        global $USER;

        $params = self::validate_parameters(self::studentid_parameters(), [
            'query' => $query,
            'scheduler' => $scheduler,
            'groupids' => $groupids,
        ]);

        $scheduler = scheduler::load_by_id($params['scheduler']);
        $context = $scheduler->get_context();
        self::validate_context($context);
        if (isguestuser()) {
            throw new \moodle_exception('noguest');
        }

        $permissions = new scheduler_permissions($context, (int) $USER->id);
        $permissions->ensure($permissions->can_edit_own_slots());
        $candidates = rules::for_current_user($scheduler)->get_schedulable_students();

        $groupid = (int) ($params['groupids'] ?? 0);
        if ($groupid > 0) {
            $group = groups_get_group($groupid);
            if (!$group || (int) $group->courseid !== (int) $scheduler->get_courseid()) {
                throw new \moodle_exception('invalidgroupid', 'error');
            }
            // A group outside the caller's groups gets the answer of a foreign group, so no group is told apart.
            $restriction = $permissions->get_group_restriction();
            if ($restriction !== null && !in_array($groupid, $restriction, true)) {
                throw new \moodle_exception('invalidgroupid', 'error');
            }
            $candidates = array_intersect_key($candidates, groups_get_members($groupid, 'u.id'));
        }

        $students = [];
        foreach ($candidates as $id => $student) {
            $fullname = fullname($student);
            if (mb_stripos($fullname, $params['query']) !== false) {
                $students[] = ['id' => (int) $id, 'fullname' => $fullname];
            }
        }

        return $students;
    }

    /**
     * Describes the return value of studentid().
     *
     * @return external_multiple_structure
     */
    public static function studentid_returns() {
        return new external_multiple_structure(
            new external_single_structure([
                'id' => new external_value(PARAM_INT, 'User ID'),
                'fullname' => new external_value(PARAM_NOTAGS, 'User fullname'),
            ])
        );
    }
}
