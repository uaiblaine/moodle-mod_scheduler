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

use mod_scheduler\model\appointment;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\permissions_manager;
use mod_scheduler\permission\scheduler_permissions;

/**
 * The rows of the appointment overview (datelist.php): one teacher's appointments in this scheduler, this course or
 * the whole site.
 *
 * The page's capabilities are read in the activity's own context. A row of another activity is kept only when the
 * viewer could open it now: the course is accessible, the activity is visible to the viewer, and the viewer holds a
 * teacher-side capability there (canseeotherteachersbooking for another teacher's slot). A row of another teacher's
 * slot is also kept only when its student is in the groups the viewer may see there ({@see rules::get_group_restriction()},
 * narrowed on the page's own activity to the active group of its group menu). Each row carries its own
 * activity's context and scheduler, so its notes are formatted with that activity's settings.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overview {
    /** @var string[] capabilities that open the teacher side of view.php, plus attend for a slot's own teacher */
    const TEACHER_CAPABILITIES = [
        'mod/scheduler:manage',
        'mod/scheduler:manageallappointments',
        'mod/scheduler:canseeotherteachersbooking',
        'mod/scheduler:attend',
    ];

    /**
     * The scope to serve: 'course' and 'site' only with seeoverviewoutsideactivity in the activity.
     *
     * @param \context $context the scheduler's module context
     * @param string $scope the requested scope
     * @return string 'activity', 'course' or 'site'
     */
    public static function resolve_scope(\context $context, string $scope): string {
        global $USER;

        if (!in_array($scope, ['course', 'site'], true)) {
            return 'activity';
        }
        if (!permissions_manager::holds('mod/scheduler:seeoverviewoutsideactivity', $context, (int) $USER->id)) {
            return 'activity';
        }
        return $scope;
    }

    /**
     * The teacher whose appointments are listed: another teacher only with canseeotherteachersbooking in the
     * activity; 0 stands for the viewer.
     *
     * @param \context $context the scheduler's module context
     * @param int $teacherid the requested teacher, 0 for the viewer
     * @return int
     */
    public static function resolve_teacherid(\context $context, int $teacherid): int {
        global $USER;

        if (!permissions_manager::holds('mod/scheduler:canseeotherteachersbooking', $context, (int) $USER->id)) {
            return 0;
        }
        $teacherid = max(0, $teacherid);
        // A teacher outside the viewer's groups is an unknown teacher: the viewer's own rows.
        if ($teacherid && !(new scheduler_permissions($context, (int) $USER->id))->teacher_in_scope($teacherid)) {
            return 0;
        }
        return $teacherid;
    }

    /**
     * The overview rows the viewer may see.
     *
     * @param scheduler $scheduler the scheduler of the page
     * @param string $scope a scope from {@see resolve_scope()}
     * @param int $teacherid a teacher from {@see resolve_teacherid()}, 0 for the viewer
     * @param string $sort an ORDER BY clause from the table, '' for the start time
     * @param int $viewerid the viewing user
     * @param int $activegroup the active group of the page's group menu, 0 for "all"; it narrows the rows of the
     *        page's own activity, the viewer's own slots included
     * @return array rows keyed by appointment id, each with 'context' (context_module), 'scheduler' (scheduler),
     *         'departmentdisplay' (escaped, '' when the department is not an identity field there) and 'showgrade'
     *         ({@see rules::can_view_grade()}); 'grade' is null where it is false. While a row hides its grade the rows
     *         are not sorted by grade, since their order would tell it
     */
    public static function get_rows(
        scheduler $scheduler,
        string $scope,
        int $teacherid,
        string $sort,
        int $viewerid,
        int $activegroup = 0
    ): array {
        global $DB;

        $params = [
            'teacherid' => $teacherid ?: $viewerid,
            'courseid' => $scheduler->courseid,
            'schedulerid' => $scheduler->id,
        ];
        $scopecond = '';
        if ($scope === 'activity') {
            $scopecond = ' AND sc.id = :schedulerid';
        } else if ($scope === 'course') {
            $scopecond = ' AND c.id = :courseid';
        }

        $ufields = \core_user\fields::for_name()->with_userpic()->including('email', 'department');
        $studselect = $ufields->get_sql('u1', true, 'student', 'studentid', false)->selects;
        $teacherselect = $ufields->get_sql('u2', true, '', 'teacherid', false)->selects;

        $sql = "SELECT a.id AS id,
                       $studselect, " .
                       $DB->sql_fullname('u1.firstname', 'u1.lastname') . " AS studentfullname,
                       a.appointmentnote,
                       a.appointmentnoteformat,
                       a.teachernote,
                       a.teachernoteformat,
                       a.grade,
                       sc.name,
                       sc.id AS schedulerid,
                       sc.scale,
                       c.shortname AS courseshort,
                       c.id AS courseid,
                       $teacherselect,
                       s.id AS sid,
                       s.starttime,
                       s.duration,
                       s.appointmentlocation,
                       s.notes,
                       s.notesformat
                  FROM {course} c
                  JOIN {scheduler} sc ON sc.course = c.id
                  JOIN {scheduler_slots} s ON s.schedulerid = sc.id
                  JOIN {scheduler_appointment} a ON a.slotid = s.id
                  JOIN {user} u1 ON u1.id = a.studentid
                  JOIN {user} u2 ON u2.id = s.teacherid
                 WHERE s.teacherid = :teacherid $scopecond
              ORDER BY " . ($sort !== '' ? $sort . ', ' : '') . 's.starttime, a.id';

        $rows = [];
        $activities = [];
        foreach ($DB->get_records_sql($sql, $params) as $id => $row) {
            $key = (int) $row->schedulerid;
            if (!array_key_exists($key, $activities)) {
                $activities[$key] = self::load_activity((int) $row->courseid, $key, $viewerid);
            }
            $activity = $activities[$key];
            if (!$activity) {
                continue;
            }

            $capabilities = ((int) $row->teacherid === $viewerid)
                ? self::TEACHER_CAPABILITIES
                : ['mod/scheduler:canseeotherteachersbooking'];
            if (!permissions_manager::holds_any($capabilities, $activity->context, $viewerid)) {
                continue;
            }

            $row->context = $activity->context;
            $row->scheduler = $activity->scheduler;
            $row->departmentdisplay = $activity->showdepartment ? s((string) $row->studentdepartment) : '';
            $rows[$id] = $row;
        }
        $rows = self::filter_rows_by_groups($rows, $activities, (int) $scheduler->id, $viewerid, $activegroup);

        $hidden = false;
        foreach ($rows as $row) {
            $slot = new slot($row->scheduler);
            $slot->load_record((object) ['id' => $row->sid, 'teacherid' => $row->teacherid]);
            $appointment = new appointment($slot);
            $appointment->load_record((object) ['id' => $row->id, 'studentid' => $row->studentid]);
            $row->showgrade = $activities[(int) $row->schedulerid]->rules->can_view_grade($appointment);
            if (!$row->showgrade) {
                $row->grade = null;
                $hidden = $hidden || $row->scale != 0;
            }
        }

        $sortkeys = explode(',', $sort);
        $othersortkeys = preg_grep('/^\s*grade\b/i', $sortkeys, PREG_GREP_INVERT);
        if ($hidden && count($othersortkeys) < count($sortkeys)) {
            return self::get_rows($scheduler, $scope, $teacherid, implode(',', $othersortkeys), $viewerid, $activegroup);
        }
        return $rows;
    }

    /**
     * Keep the rows whose student is in the groups the viewer may see in the row's activity.
     *
     * Another teacher's slot is bounded by the viewer's group restriction there; on the page's own activity by the
     * active group too. The viewer's own slots are bounded only by an active group chosen on the page's activity,
     * since the viewer's own slot list shows every booking of theirs.
     *
     * @param array $rows rows keyed by appointment id
     * @param array $activities activities from {@see load_activity()} keyed by scheduler id
     * @param int $pageschedulerid the scheduler of the page
     * @param int $viewerid the viewing user
     * @param int $activegroup the active group of the page's group menu, 0 for "all"
     * @return array the rows kept, keys and order kept
     */
    protected static function filter_rows_by_groups(
        array $rows,
        array $activities,
        int $pageschedulerid,
        int $viewerid,
        int $activegroup
    ): array {
        $kept = [];
        foreach ($activities as $schedulerid => $activity) {
            if (!$activity) {
                continue;
            }
            $onpage = $schedulerid === $pageschedulerid;
            $others = $onpage ? $activity->rules->get_visible_group_ids($activegroup)
                : $activity->rules->get_group_restriction();
            $own = ($onpage && $activegroup > 0) ? $others : null;

            foreach ([true, false] as $isown) {
                $scope = $isown ? $own : $others;
                $studentids = [];
                foreach ($rows as $row) {
                    if ((int) $row->schedulerid === $schedulerid && ((int) $row->teacherid === $viewerid) === $isown) {
                        $studentids[] = (int) $row->studentid;
                    }
                }
                foreach (rules::filter_users_in_groups($studentids, $scope) as $studentid) {
                    $kept[$schedulerid][$isown ? 1 : 0][$studentid] = true;
                }
            }
        }

        return array_filter($rows, function ($row) use ($kept, $viewerid) {
            $isown = (int) $row->teacherid === $viewerid ? 1 : 0;
            return isset($kept[(int) $row->schedulerid][$isown][(int) $row->studentid]);
        });
    }

    /**
     * An activity of a row, or null when the viewer could not open it now.
     *
     * @param int $courseid
     * @param int $schedulerid
     * @param int $viewerid
     * @return \stdClass|null with 'context', 'scheduler', 'showdepartment' and 'rules'
     */
    protected static function load_activity(int $courseid, int $schedulerid, int $viewerid): ?\stdClass {
        $course = get_course($courseid);
        // Only an active enrolment counts, as in holds(); a lapsed teacher let in as a guest is refused by holds() below.
        if (!can_access_course($course, $viewerid, '', true)) {
            return null;
        }

        $instances = get_fast_modinfo($course, $viewerid)->get_instances_of('scheduler');
        if (!array_key_exists($schedulerid, $instances) || !$instances[$schedulerid]->uservisible) {
            return null;
        }

        $cm = $instances[$schedulerid];
        $context = \context_module::instance($cm->id);
        $identity = \core_user\fields::get_identity_fields($context);
        $scheduler = scheduler::load_by_id($schedulerid);
        return (object) [
            'context' => $context,
            'scheduler' => $scheduler,
            'showdepartment' => in_array('department', $identity, true),
            'rules' => new rules($scheduler, new scheduler_permissions($context, $viewerid), $viewerid),
        ];
    }
}
