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
use mod_scheduler\permission\scheduler_permissions;

/**
 * Counts of the statistics screen (viewstatistics.php).
 *
 * A user who may see every teacher's slots ({@see scheduler_permissions::can_see_all_slots()}) gets the counts of
 * the slots in their scope: every slot, or, in separate groups mode without accessallgroups
 * ({@see scheduler_permissions::get_group_restriction()}), those of teachers who are members of one of their groups
 * and their own ({@see scheduler_permissions::teacher_in_scope()}). Any other user gets those of their own slots
 * only, in every count. The page builds one instance per request and asks it every figure it prints, so no figure
 * is read past that scope.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class statistics {
    /** @var scheduler the scheduler counted */
    protected $scheduler;

    /** @var int the viewing user */
    protected $userid;

    /** @var scheduler_permissions permissions of the viewing user */
    protected $permissions;

    /** @var int|null the only teacher whose slots are counted, null for every teacher */
    protected $teacherid;

    /** @var int[]|null the groups whose students are counted, from {@see rules::get_visible_group_ids()} */
    protected $visiblegroups;

    /**
     * The statistics one user may see.
     *
     * @param scheduler $scheduler
     * @param scheduler_permissions $permissions permissions of the viewing user in the scheduler
     * @param int $userid the viewing user
     * @param int[]|null $visiblegroups from {@see rules::get_visible_group_ids()}; null for every group
     */
    public function __construct(scheduler $scheduler, scheduler_permissions $permissions, int $userid, ?array $visiblegroups) {
        $this->scheduler = $scheduler;
        $this->permissions = $permissions;
        $this->userid = $userid;
        $this->teacherid = $permissions->can_see_all_slots() ? null : $userid;
        $this->visiblegroups = $visiblegroups;
    }

    /**
     * The only teacher whose slots are counted.
     *
     * @return int|null null for every teacher
     */
    public function get_teacherid(): ?int {
        return $this->teacherid;
    }

    /**
     * An SQL condition that a slot is of a teacher in the viewer's scope: the one condition of every figure.
     *
     * The same scope as {@see scheduler_permissions::teacher_in_scope()}: the viewer's own slots, and with a group
     * restriction those of the members of the restricted groups.
     *
     * @param string $column the slot's teacher column, e.g. 's.teacherid'
     * @return array [string $sql, array $params], the SQL to append after AND ('1 = 1' for every teacher)
     */
    protected function teacher_condition(string $column): array {
        global $DB;

        if ($this->teacherid !== null) {
            return ["$column = :stteacher", ['stteacher' => $this->teacherid]];
        }
        $restriction = $this->permissions->get_group_restriction();
        if ($restriction === null) {
            return ['1 = 1', []];
        }
        $own = (int) $this->userid;
        if (!$restriction) {
            return ["$column = :stme", ['stme' => $own]];
        }
        [$insql, $params] = $DB->get_in_or_equal($restriction, SQL_PARAMS_NAMED, 'stscope');
        $sql = "($column = :stme OR $column IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid $insql))";
        return [$sql, ['stme' => $own] + $params];
    }

    /**
     * The figures of the overall tab: students who attended and who are booked but not yet seen
     * ({@see overall_counts()}), and the free slots of the user and of the other teachers counted.
     *
     * @param array $attendees the students counted (the page's group filter applied), keyed by user id
     * @return \stdClass with int 'attended', 'registered', 'freeowned' and 'freenotowned'
     */
    public function overall(array $attendees): \stdClass {
        global $DB;

        $counts = self::overall_counts($this->scheduler, $attendees, $this->teacherid, $this->teacher_condition('s.teacherid'));

        $sql = "SELECT COUNT(DISTINCT s.id)
                  FROM {scheduler_slots} s
             LEFT JOIN {scheduler_appointment} a ON s.id = a.slotid
                 WHERE s.schedulerid = :schedulerid AND s.teacherid = :userid AND a.attended IS NULL";
        $params = ['schedulerid' => $this->scheduler->id, 'userid' => $this->userid];
        $counts->freeowned = (int) $DB->count_records_sql($sql, $params);

        $counts->freenotowned = 0;
        if ($this->teacherid === null) {
            // Per teacher, so that a viewer bounded to their groups counts only the teachers of those groups.
            $sql = "SELECT s.teacherid, COUNT(DISTINCT s.id) AS free
                      FROM {scheduler_slots} s
                 LEFT JOIN {scheduler_appointment} a ON s.id = a.slotid
                     WHERE s.schedulerid = :schedulerid AND s.teacherid <> :userid AND a.attended IS NULL
                  GROUP BY s.teacherid";
            foreach ($DB->get_records_sql($sql, $params) as $row) {
                if ($this->permissions->teacher_in_scope((int) $row->teacherid)) {
                    $counts->freenotowned += (int) $row->free;
                }
            }
        }
        return $counts;
    }

    /**
     * Summed slot duration per student over all their appointments, attended or not.
     *
     * @return array records with 'studentid' and 'totaltime', keyed by student id
     */
    public function student_durations(): array {
        global $DB;

        [$tsql, $params] = $this->teacher_condition('s.teacherid');
        $sql = "SELECT a.studentid, SUM(s.duration) AS totaltime
                  FROM {scheduler_slots} s
                  JOIN {scheduler_appointment} a ON s.id = a.slotid
                 WHERE a.studentid > 0 AND s.schedulerid = :schedulerid AND $tsql
              GROUP BY a.studentid";
        return $DB->get_records_sql($sql, ['schedulerid' => $this->scheduler->id] + $params);
    }

    /**
     * Summed slot duration per teacher; a slot counts once per booked student of the visible groups.
     *
     * @return array records with 'teacherid' and 'totaltime', keyed by teacher id
     */
    public function staff_durations(): array {
        global $DB;

        [$tsql, $tparams] = $this->teacher_condition('s.teacherid');
        [$gsql, $gparams] = self::group_condition($this->visiblegroups, 'a.studentid');
        $sql = "SELECT s.teacherid, SUM(s.duration) AS totaltime
                  FROM {scheduler_slots} s
                  JOIN {scheduler_appointment} a ON a.slotid = s.id
                 WHERE s.schedulerid = :schedulerid AND a.studentid IS NOT NULL AND $tsql AND $gsql
              GROUP BY s.teacherid";
        return $DB->get_records_sql($sql, ['schedulerid' => $this->scheduler->id] + $tparams + $gparams);
    }

    /**
     * The booked start times with the number of their appointments of the visible groups' students and the longest
     * slot duration; slots of several teachers at one start time count once.
     *
     * @return array records with 'starttime', 'groupsize' and 'duration', keyed by start time, largest group first
     */
    public function booked_start_times(): array {
        global $DB;

        [$tsql, $tparams] = $this->teacher_condition('s.teacherid');
        [$gsql, $gparams] = self::group_condition($this->visiblegroups, 'a.studentid');
        $sql = "SELECT s.starttime, COUNT(*) AS groupsize, MAX(s.duration) AS duration
                  FROM {scheduler_slots} s
                  JOIN {scheduler_appointment} a ON a.slotid = s.id
                 WHERE a.studentid IS NOT NULL AND s.schedulerid = :schedulerid AND $tsql AND $gsql
              GROUP BY s.starttime
              ORDER BY groupsize DESC";
        return $DB->get_records_sql($sql, ['schedulerid' => $this->scheduler->id] + $tparams + $gparams);
    }

    /**
     * Students who attended, and students booked but not yet seen, among the students listed.
     *
     * A student with an attended appointment counts as attended only, so the two counts and the students without
     * any appointment add up to the number of students listed.
     *
     * @param scheduler $scheduler
     * @param array $attendees the students counted (the page's group filter applied), keyed by user id
     * @param int|null $teacherid count only the appointments in this teacher's slots, null for every teacher
     * @param array|null $condition [string $sql, array $params] a condition on the slot (alias s) that replaces
     *        $teacherid, as {@see teacher_condition()} builds it
     * @return \stdClass with int 'attended' and 'registered'
     */
    public static function overall_counts(
        scheduler $scheduler,
        array $attendees,
        ?int $teacherid = null,
        ?array $condition = null
    ): \stdClass {
        global $DB;

        $params = ['schedulerid' => $scheduler->id];
        $teachersql = '';
        if ($condition !== null) {
            $teachersql = 'AND ' . $condition[0];
            $params += $condition[1];
        } else if ($teacherid !== null) {
            $teachersql = 'AND s.teacherid = :teacherid';
            $params['teacherid'] = $teacherid;
        }
        $sql = "SELECT a.studentid, MAX(a.attended) AS anyattended
                  FROM {scheduler_slots} s
                  JOIN {scheduler_appointment} a ON a.slotid = s.id
                 WHERE s.schedulerid = :schedulerid $teachersql
              GROUP BY a.studentid";
        $counts = (object) ['attended' => 0, 'registered' => 0];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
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
