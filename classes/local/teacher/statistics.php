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

namespace mod_scheduler\local\teacher;

use mod_scheduler\model\scheduler;

/**
 * Counts of the statistics screen (viewstatistics.php).
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class statistics {
    /**
     * Students who attended, and students booked but not yet seen, among the students listed.
     *
     * A student with an attended appointment counts as attended only, so the two counts and the students without
     * any appointment add up to the number of students listed.
     *
     * @param scheduler $scheduler
     * @param array $attendees the students counted (the page's group filter applied), keyed by user id
     * @return \stdClass with int 'attended' and 'registered'
     */
    public static function overall_counts(scheduler $scheduler, array $attendees): \stdClass {
        global $DB;

        $sql = "SELECT a.studentid, MAX(a.attended) AS anyattended
                  FROM {scheduler_slots} s
                  JOIN {scheduler_appointment} a ON a.slotid = s.id
                 WHERE s.schedulerid = :schedulerid
              GROUP BY a.studentid";
        $counts = (object) ['attended' => 0, 'registered' => 0];
        foreach ($DB->get_records_sql($sql, ['schedulerid' => $scheduler->id]) as $row) {
            if (!array_key_exists((int) $row->studentid, $attendees)) {
                continue;
            }
            if ((int) $row->anyattended === 1) {
                $counts->attended++;
            } else {
                $counts->registered++;
            }
        }
        return $counts;
    }

    /**
     * An SQL condition that a user column belongs to a member of one of the groups, for the breakdowns.
     *
     * @param int[]|null $groupids from {@see rules::get_visible_group_ids()}; null for no condition, empty for none
     * @param string $usercolumn the column holding the user id, e.g. 'a.studentid'
     * @return array [string $sql, array $params], the SQL to append after AND ('1 = 1' when there is no condition)
     */
    public static function group_condition(?array $groupids, string $usercolumn): array {
        global $DB;

        if ($groupids === null) {
            return ['1 = 1', []];
        }
        if (!$groupids) {
            return ['1 = 0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'stgrp');
        $sql = "EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.userid = $usercolumn AND gm.groupid $insql)";
        return [$sql, $params];
    }
}
