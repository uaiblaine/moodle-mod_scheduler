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

namespace mod_scheduler\local;

use mod_scheduler\course_group_helper;

/**
 * Finds and repairs what earlier versions left wrong in the database; run once by the upgrade, and for the groups also
 * by each restore.
 *
 * Rows that are wrong by themselves are corrected here. What needs the gradebook, the calendar or the groups API of an
 * activity is left to one {@see \mod_scheduler\task\repair_scheduler} per activity, so that an upgrade does not depend
 * on the size of the site.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class repair {
    /**
     * Correct the rows and queue the repair of every activity that needs one.
     */
    public static function queue_all(): void {
        self::delete_orphan_appointments();

        $schedulerids = array_unique(array_merge(
            self::clear_placeholder_grades(),
            self::find_wrong_events(),
            self::find_open_anonymous_groups()
        ));
        foreach ($schedulerids as $schedulerid) {
            $task = new \mod_scheduler\task\repair_scheduler();
            $task->set_custom_data(['schedulerid' => $schedulerid]);
            \core\task\manager::queue_adhoc_task($task, true);
        }
    }

    /**
     * Repair one activity: its grades in the gradebook, its calendar events when they are wrong, and the groups of its
     * anonymous slots. Finding nothing wrong any more, it changes nothing.
     *
     * @param int $schedulerid
     */
    public static function repair_scheduler(int $schedulerid): void {
        if (!get_coursemodule_from_instance('scheduler', $schedulerid)) {
            return;
        }

        $scheduler = \mod_scheduler\model\scheduler::load_by_id($schedulerid);
        if ($scheduler->uses_grades()) {
            scheduler_update_grades($scheduler->get_data());
        }
        if (self::find_wrong_events($schedulerid)) {
            $scheduler->rebuild_calendar();
        }
        self::close_anonymous_groups($schedulerid, (int) $scheduler->courseid);
    }

    /**
     * Close to the course the generated groups of the activity's anonymous slots, keeping them usable in activities.
     *
     * A restore asks for it too: core gives a group back with the visibility it had in the backup.
     *
     * @param int $schedulerid
     * @param int $courseid the course of the activity
     */
    public static function close_anonymous_groups(int $schedulerid, int $courseid): void {
        foreach (self::open_anonymous_groups($schedulerid) as $group) {
            course_group_helper::set_group_visibility((int) $group->groupid, $courseid, GROUPS_VISIBILITY_MEMBERS);
        }
    }

    /**
     * Turn the grade -1 into no grade.
     *
     * The appointment form stored the value of its "No grade" option as a grade. No grade can be -1: points start at 0
     * and the levels of a scale at 1.
     *
     * @return int[] ids of the activities whose gradebook grades counted a -1
     */
    private static function clear_placeholder_grades(): array {
        global $DB;

        $schedulerids = $DB->get_fieldset_sql(
            'SELECT DISTINCT s.schedulerid
               FROM {scheduler_appointment} a
               JOIN {scheduler_slots} s ON s.id = a.slotid
               JOIN {scheduler} sc ON sc.id = s.schedulerid
              WHERE a.grade = -1 AND sc.scale <> 0'
        );
        $DB->set_field('scheduler_appointment', 'grade', null, ['grade' => -1]);
        return array_map('intval', $schedulerids);
    }

    /**
     * Delete the appointments whose slot no longer exists, and their files.
     *
     * A booking made while its slot was being deleted stayed as such a row, which no page, export or privacy request
     * reaches.
     */
    private static function delete_orphan_appointments(): void {
        global $DB;

        $orphaned = 'NOT EXISTS (SELECT 1 FROM {scheduler_slots} s WHERE s.id = {scheduler_appointment}.slotid)';
        if ($DB->record_exists_select('scheduler_appointment', $orphaned)) {
            $DB->delete_records_select('scheduler_appointment', $orphaned);
            appointment_files::delete_orphans(fn() => \core_php_time_limit::raise());
        }
    }

    /**
     * The activities whose slot events are not those of their slots: an event with the id of another activity's slot or
     * of none, two events of one slot for the same user, or a coming, unattended booking with no event of its student.
     *
     * Core restores the events of an activity with the slot ids of the backup, and one event for all the students of a
     * slot; the plugin then moved or deleted them with the slots of the other activity.
     *
     * @param int $schedulerid look at this activity only, 0 for all
     * @return int[] activity ids
     */
    private static function find_wrong_events(int $schedulerid = 0): array {
        global $DB;

        $student = $DB->sql_concat("'SSstu:'", 's.id');
        $teacher = $DB->sql_concat("'SSsup:'", 's.id');
        $isslotevent = '(' . $DB->sql_like('e.eventtype', ':student') . ' OR ' . $DB->sql_like('e.eventtype', ':teacher') . ')';
        $types = ['student' => 'SSstu:%', 'teacher' => 'SSsup:%'];
        $only = $schedulerid ? ['schedulerid' => $schedulerid] : [];
        $eventof = $schedulerid ? 'AND e.instance = :schedulerid' : '';
        $slotof = $schedulerid ? 'AND s.schedulerid = :schedulerid' : '';

        $foreign = $DB->get_fieldset_sql(
            "SELECT DISTINCT e.instance
               FROM {event} e
               JOIN {scheduler} sc ON sc.id = e.instance
              WHERE e.modulename = 'scheduler' AND $isslotevent $eventof
                    AND NOT EXISTS (SELECT 1
                                      FROM {scheduler_slots} s
                                     WHERE s.schedulerid = e.instance AND (e.eventtype = $student OR e.eventtype = $teacher))",
            $types + $only
        );
        $double = $DB->get_fieldset_sql(
            "SELECT DISTINCT d.instance
               FROM (SELECT e.instance, e.eventtype, e.userid
                       FROM {event} e
                       JOIN {scheduler} sc ON sc.id = e.instance
                      WHERE e.modulename = 'scheduler' AND $isslotevent $eventof
                   GROUP BY e.instance, e.eventtype, e.userid
                     HAVING COUNT(e.id) > 1) d",
            $types + $only
        );
        $missing = $DB->get_fieldset_sql(
            "SELECT DISTINCT s.schedulerid
               FROM {scheduler_slots} s
               JOIN {scheduler_appointment} a ON a.slotid = s.id
              WHERE s.starttime > :now AND a.attended = 0 $slotof
                    AND NOT EXISTS (SELECT 1
                                      FROM {event} e
                                     WHERE e.modulename = 'scheduler' AND e.instance = s.schedulerid
                                           AND e.eventtype = $student AND e.userid = a.studentid)",
            ['now' => time()] + $only
        );
        return array_values(array_unique(array_map('intval', array_merge($foreign, $double, $missing))));
    }

    /**
     * The activities with a group of an anonymous slot that the whole course sees.
     *
     * @return int[] activity ids
     */
    private static function find_open_anonymous_groups(): array {
        return array_values(array_unique(array_map(fn($group) => (int) $group->schedulerid, self::open_anonymous_groups())));
    }

    /**
     * The generated groups of anonymous slots that the whole course sees, as every group was created before they
     * followed the slot. A visibility somebody chose since is not theirs to find.
     *
     * @param int $schedulerid look at this activity only, 0 for all
     * @return \stdClass[] with groupid and schedulerid
     */
    private static function open_anonymous_groups(int $schedulerid = 0): array {
        global $DB;

        return $DB->get_records_sql(
            'SELECT s.id, s.schedulerid, g.id AS groupid
               FROM {scheduler_slots} s
               JOIN {groups} g ON g.id = s.coursegroupid
              WHERE s.visibility = :anonymous AND g.visibility = :open AND ' . $DB->sql_like('g.idnumber', ':generated')
                . ($schedulerid ? ' AND s.schedulerid = :schedulerid' : ''),
            [
                'anonymous' => SCHEDULER_VISIBILITY_ANONYMOUS,
                'open' => GROUPS_VISIBILITY_ALL,
                'generated' => $DB->sql_like_escape(course_group_helper::GENERATED_IDNUMBER_PREFIX) . '%',
            ] + ($schedulerid ? ['schedulerid' => $schedulerid] : [])
        );
    }
}
