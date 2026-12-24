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
 * What a teacher-side user may act on in one scheduler: which subpage, slot, teacher, student, group and message
 * recipient.
 *
 * Every teacher-side door (the screens of teacherview.php, its controller, the slot and message forms and
 * viewstudent.php) asks these functions instead of trusting a posted id, and the lists the screens offer are built
 * from the same functions, so a value the screen did not offer is refused. A refusal throws before anything is
 * written.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rules {
    /** @var scheduler the scheduler acted on */
    protected $scheduler;

    /** @var scheduler_permissions permissions of the acting user in the scheduler */
    protected $permissions;

    /** @var int id of the acting user */
    protected $userid;

    /** @var array|null schedulable students, keyed by user id, once computed */
    protected $students = null;

    /** @var array|null the students whose grade the gradebook hides from the user, as keys, once read */
    protected $hiddengrades = null;

    /**
     * Rules of one user in one scheduler.
     *
     * @param scheduler $scheduler
     * @param scheduler_permissions $permissions permissions of the same user in the scheduler's context
     * @param int $userid the acting user; the identity checks of {@see can_show_recipient_emails()} read $USER
     */
    public function __construct(scheduler $scheduler, scheduler_permissions $permissions, int $userid) {
        $this->scheduler = $scheduler;
        $this->permissions = $permissions;
        $this->userid = $userid;
    }

    /**
     * The rules of the current user in a scheduler.
     *
     * @param scheduler $scheduler
     * @return self
     */
    public static function for_current_user(scheduler $scheduler): self {
        global $USER;
        $permissions = new scheduler_permissions($scheduler->get_context(), $USER->id);
        return new self($scheduler, $permissions, (int) $USER->id);
    }

    /**
     * Whether the user holds a capability in the scheduler's context.
     *
     * @param string $capability full capability name
     * @return bool
     */
    protected function has(string $capability): bool {
        return permissions_manager::holds($capability, $this->scheduler->get_context(), $this->userid);
    }

    /**
     * The slot list to serve: every teacher's slots only to a user who may see them all, else the user's own.
     *
     * @param string $requested the subpage the request asked for
     * @return string 'allappointments' or 'myappointments'
     */
    public function resolve_subpage(string $requested): string {
        if ($requested === 'allappointments' && $this->permissions->can_see_all_slots()) {
            return 'allappointments';
        }
        return 'myappointments';
    }

    /**
     * Whether the user may edit a slot.
     *
     * @param slot $slot
     * @return bool
     */
    public function can_edit_slot(slot $slot): bool {
        return $this->permissions->can_edit_slot($slot);
    }

    /**
     * Refuse a slot the user may not edit; its form shows the bookings, the confidential notes and the meeting link.
     *
     * @param slot $slot
     * @throws \moodle_exception nopermissions
     */
    public function require_editable_slot(slot $slot): void {
        $this->permissions->ensure($this->can_edit_slot($slot));
    }

    /**
     * Refuse creating slots to a user who may not manage slots.
     *
     * @throws \moodle_exception nopermissions
     */
    public function require_can_add_slots(): void {
        $this->permissions->ensure($this->permissions->can_edit_own_slots());
    }

    /**
     * The teacher to store on a slot, from the posted one.
     *
     * Without canscheduletootherteachers the posted id is ignored: a new slot is the user's own and an existing slot
     * keeps its teacher. With it, the slot may go to any teacher of {@see get_assignable_teachers()}; an
     * existing slot posted with its own teacher, or with none, keeps that teacher even if they are no longer
     * available.
     *
     * @param mixed $requested the posted teacher id
     * @param slot|null $existing the slot being updated, null for a new slot
     * @return int the teacher id to store
     * @throws \moodle_exception invaliduser when the posted teacher is not available
     */
    public function resolve_slot_teacher($requested, ?slot $existing = null): int {
        $requested = (int) $requested;
        if (!$this->has('mod/scheduler:canscheduletootherteachers')) {
            return $existing ? (int) $existing->teacherid : $this->userid;
        }

        if ($existing && ($requested === 0 || $requested === (int) $existing->teacherid)) {
            return (int) $existing->teacherid;
        }

        if ($requested <= 0 || !array_key_exists($requested, $this->get_assignable_teachers())) {
            throw new \moodle_exception('invaliduser', 'error');
        }
        return $requested;
    }

    /**
     * The teachers a slot may be given to by a user who may schedule for other teachers: the activity's available
     * teachers ({@see scheduler::get_available_teachers()}) in the user's scope
     * ({@see scheduler_permissions::teacher_in_scope()}). The slot form offers this list and
     * {@see resolve_slot_teacher()} accepts nothing else.
     *
     * @return array user records keyed by id
     */
    public function get_assignable_teachers(): array {
        return $this->teachers_in_scope($this->scheduler->get_available_teachers());
    }

    /**
     * The teachers among some user records who are in the user's scope
     * ({@see scheduler_permissions::teacher_in_scope()}), keys kept.
     *
     * @param array $teachers user records keyed by id
     * @return array
     */
    public function teachers_in_scope(array $teachers): array {
        return array_filter($teachers, fn($teacher) => $this->permissions->teacher_in_scope((int) $teacher->id));
    }

    /**
     * The slots "force when overlap" would delete, reloaded now: every conflict must be a slot of this scheduler that
     * the user may edit and that holds no booking in the database at this moment, else nothing is deleted.
     *
     * The bookings are counted again from the database rather than taken from the conflict records, and the caller
     * deletes right after this call. A booking that lands between the count and the delete is not prevented (no lock
     * is taken); the window is the length of one request's delete loop.
     *
     * @param array $conflicts records from {@see scheduler::get_conflicts()}
     * @param bool $force whether the user asked to force
     * @return slot[]|null the freshly loaded slots to delete, or null when the conflicts may not be resolved
     */
    public function resolve_conflicts(array $conflicts, bool $force): ?array {
        global $DB;

        if (!$force) {
            return null;
        }

        $slots = [];
        foreach ($conflicts as $conflict) {
            if ((int) $conflict->isself !== 1) {
                return null;
            }
            $slot = $this->scheduler->get_slot((int) $conflict->id);
            if (!$this->permissions->can_edit_slot($slot)) {
                return null;
            }
            if ($DB->count_records('scheduler_appointment', ['slotid' => $slot->id]) !== 0) {
                return null;
            }
            $slots[] = $slot;
        }
        return $slots;
    }

    /**
     * Whether "force when overlap" may delete every conflicting slot; {@see resolve_conflicts()}.
     *
     * @param array $conflicts records from {@see scheduler::get_conflicts()}
     * @param bool $force whether the user asked to force
     * @return bool
     */
    public function can_resolve_conflicts(array $conflicts, bool $force): bool {
        return $this->resolve_conflicts($conflicts, $force) !== null;
    }

    /**
     * The conflicts the user may see listed: their own slots anywhere; the slots, anywhere, of the teacher the user is
     * scheduling for when they may schedule for other teachers (that teacher comes from {@see resolve_slot_teacher()},
     * so it is never a posted id taken whole); and other teachers' slots of this scheduler when the user may see
     * every slot here. The others still block; they are only not described.
     *
     * @param array $conflicts records from {@see scheduler::get_conflicts()}
     * @param int $teacherid the resolved teacher of the slot being saved, 0 when none
     * @return array the visible records, keys kept
     */
    public function visible_conflicts(array $conflicts, int $teacherid = 0): array {
        $seeall = $this->permissions->can_see_all_slots();
        $forteacher = $teacherid > 0
            && ($teacherid === $this->userid || $this->has('mod/scheduler:canscheduletootherteachers'));
        return array_filter($conflicts, function ($conflict) use ($seeall, $forteacher, $teacherid) {
            $owner = (int) $conflict->teacherid;
            if ($owner === $this->userid) {
                return true;
            }
            // Another teacher's slot is described only when that teacher is in the viewer's group scope.
            if (!$this->permissions->teacher_in_scope($owner)) {
                return false;
            }
            if ($forteacher && $owner === $teacherid) {
                return true;
            }
            return $seeall && (int) $conflict->isself === 1;
        });
    }

    /**
     * The groups that bound what the user sees of other users in this activity: null when nothing bounds it, else the
     * ids of the user's own groups in the activity's grouping, possibly none. Read from the user's permissions
     * ({@see scheduler_permissions::get_group_restriction()}), the one source the slot scope shares.
     *
     * @return int[]|null
     */
    public function get_group_restriction(): ?array {
        return $this->permissions->get_group_restriction();
    }

    /**
     * The groups a teacher-side screen shows, from the active group of its group menu: the active group when one is
     * chosen and the user may see it, else the user's restriction ({@see get_group_restriction()}).
     *
     * @param int $activegroup the result of groups_get_activity_group(), 0 for "all"
     * @return int[]|null null for every user, else the group ids whose members may be shown (empty: nobody)
     */
    public function get_visible_group_ids(int $activegroup): ?array {
        $restriction = $this->get_group_restriction();
        if ($activegroup > 0) {
            if ($restriction !== null && !in_array($activegroup, $restriction, true)) {
                return [];
            }
            return [$activegroup];
        }
        return $restriction;
    }

    /**
     * The users among some ids who are members of at least one of the groups given.
     *
     * @param array $userids user ids
     * @param int[]|null $groupids null for no restriction
     * @return int[] the ids kept, in the given order
     */
    public static function filter_users_in_groups(array $userids, ?array $groupids): array {
        global $DB;

        $userids = array_values(array_unique(array_map('intval', $userids)));
        if ($groupids === null) {
            return $userids;
        }
        if (!$groupids || !$userids) {
            return [];
        }

        [$gsql, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'grp');
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'usr');
        $members = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid FROM {groups_members} WHERE groupid $gsql AND userid $usql",
            $gparams + $uparams
        );
        $members = array_map('intval', $members);
        return array_values(array_filter($userids, fn($id) => in_array($id, $members, true)));
    }

    /**
     * The students who may book in this activity among the members of the groups a screen shows.
     *
     * @param int $activegroup the result of groups_get_activity_group(), 0 for "all"
     * @return array user records keyed by id
     */
    public function get_students_in_scope(int $activegroup): array {
        $groupids = $this->get_visible_group_ids($activegroup);
        if ($groupids === []) {
            return [];
        }
        return $this->scheduler->get_available_students($groupids ?? 0);
    }

    /**
     * Students the user may schedule, message or mark as seen: those who may book in this activity (active
     * enrolment, appoint, availability), restricted to the user's own groups by {@see get_group_restriction()}.
     *
     * This loads every such student, for the screens that list them; a check of given ids goes through
     * {@see find_schedulable_students()}.
     *
     * @return array user records keyed by id
     */
    public function get_schedulable_students(): array {
        if ($this->students !== null) {
            return $this->students;
        }

        $groupids = $this->get_group_restriction();
        $this->students = [];
        if ($groupids === []) {
            return $this->students;
        }
        foreach ($this->scheduler->get_available_students($groupids ?? 0) as $student) {
            $this->students[(int) $student->id] = $student;
        }
        return $this->students;
    }

    /**
     * Among some ids, the students the user may schedule, by the rules of {@see get_schedulable_students()}, querying
     * only those ids.
     *
     * Mirrors scheduler::get_available_users() for one capability: get_enrolled_users() with onlyactive and the
     * capability, the group filter, then the activity's availability conditions.
     *
     * @param array $ids user ids
     * @return array user records keyed by id
     */
    public function find_schedulable_students(array $ids): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
        if (!$ids) {
            return [];
        }
        if ($this->students !== null) {
            return array_intersect_key($this->students, array_flip($ids));
        }

        $groupids = $this->get_group_restriction();
        if ($groupids !== null) {
            $ids = self::filter_users_in_groups($ids, $groupids);
            if (!$ids) {
                return [];
            }
        }

        [$esql, $eparams] = get_enrolled_sql($this->scheduler->get_context(), 'mod/scheduler:appoint', 0, true);
        [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'stu');
        $users = $DB->get_records_sql(
            "SELECT u.* FROM {user} u JOIN ($esql) je ON je.id = u.id WHERE u.id $insql",
            array_merge($eparams, $inparams)
        );

        $modinfo = get_fast_modinfo($this->scheduler->courseid);
        $info = new \core_availability\info_module($modinfo->get_cm($this->scheduler->cmid));
        $result = [];
        foreach ($info->filter_user_list($users) as $user) {
            $result[(int) $user->id] = $user;
        }
        return $result;
    }

    /**
     * Whether a student is one the user may schedule.
     *
     * @param int $studentid
     * @return bool
     */
    public function is_schedulable_student(int $studentid): bool {
        return array_key_exists($studentid, $this->find_schedulable_students([$studentid]));
    }

    /**
     * Refuse any student the user may not schedule.
     *
     * @param array $studentids user ids
     * @return array the students' user records keyed by id
     * @throws \moodle_exception invaliduser
     */
    public function require_schedulable_students(array $studentids): array {
        $found = $this->find_schedulable_students($studentids);
        foreach ($studentids as $studentid) {
            if (!array_key_exists((int) $studentid, $found)) {
                throw new \moodle_exception('invaliduser', 'error');
            }
        }
        return $found;
    }

    /**
     * Groups the user may schedule as a group: none unless group scheduling is enabled; otherwise the course's
     * groups in the scheduler's booking grouping (all groups for grouping 0), restricted to the user's own groups
     * unless the user may access all groups.
     *
     * @return array group records keyed by id
     */
    public function get_schedulable_groups(): array {
        if (!$this->scheduler->is_group_scheduling_enabled()) {
            return [];
        }
        $userfilter = $this->has('moodle/site:accessallgroups') ? 0 : $this->userid;
        $groups = [];
        foreach (groups_get_all_groups($this->scheduler->courseid, $userfilter, $this->scheduler->bookingrouping) as $group) {
            $groups[(int) $group->id] = $group;
        }
        return $groups;
    }

    /**
     * Refuse a group the user may not schedule.
     *
     * @param int $groupid
     * @return \stdClass the group record
     * @throws \moodle_exception invalidgroupid
     */
    public function require_schedulable_group(int $groupid): \stdClass {
        $groups = $this->get_schedulable_groups();
        if (!array_key_exists($groupid, $groups)) {
            throw new \moodle_exception('invalidgroupid', 'error');
        }
        return $groups[$groupid];
    }

    /**
     * The members of a schedulable group that the user may schedule, by last and first name.
     *
     * @param int $groupid
     * @return array user records keyed by id
     * @throws \moodle_exception invalidgroupid
     */
    public function get_schedulable_group_members(int $groupid): array {
        $this->require_schedulable_group($groupid);
        $members = groups_get_members($groupid, 'u.id', 'u.lastname, u.firstname');
        $students = $this->find_schedulable_students(array_keys($members));
        $result = [];
        foreach ($members as $member) {
            if (array_key_exists((int) $member->id, $students)) {
                $result[(int) $member->id] = $students[(int) $member->id];
            }
        }
        return $result;
    }

    /**
     * The recipients of an invitation or reminder: every id must be a student the user may schedule.
     *
     * @param array $ids posted user ids; empty strings are skipped
     * @return array user records keyed by id, by last and first name
     * @throws \moodle_exception invaliduser
     */
    public function require_message_recipients(array $ids): array {
        $students = $this->find_schedulable_students(array_filter($ids, fn($id) => $id !== '' && $id !== null));
        $result = [];
        foreach ($ids as $id) {
            if ($id === '' || $id === null) {
                continue;
            }
            $id = (int) $id;
            if (!array_key_exists($id, $students)) {
                throw new \moodle_exception('invaliduser', 'error');
            }
            $result[$id] = $students[$id];
        }

        uasort($result, function ($a, $b) {
            return strcmp($a->lastname . ' ' . $a->firstname, $b->lastname . ' ' . $b->firstname);
        });
        return $result;
    }

    /**
     * Whether the message form may list the recipients' email addresses: the plugin setting asks for it and email
     * is an identity field the current user may see in this activity.
     *
     * @return bool
     */
    public function can_show_recipient_emails(): bool {
        if (!get_config('mod_scheduler', 'showemailplain')) {
            return false;
        }
        $identity = \core_user\fields::get_identity_fields($this->scheduler->get_context());
        return in_array('email', $identity, true);
    }

    /**
     * Refuse limiting a slot to one student while it holds several bookings.
     *
     * @param slot $slot
     * @throws \moodle_exception nopermissions or exclusivityoverload
     */
    public function require_forbidgroup_allowed(slot $slot): void {
        global $DB;

        $this->require_editable_slot($slot);
        // Counted in the database now, not from the bookings loaded with the slot; the caller writes right after.
        $count = $DB->count_records('scheduler_appointment', ['slotid' => $slot->id]);
        if ($count > 1) {
            throw new \moodle_exception('exclusivityoverload', 'scheduler', '', $count);
        }
    }

    /**
     * The appointments of a student the user may see, in order.
     *
     * @param appointment[] $appointments
     * @return appointment[] numerically indexed from 0
     */
    public function visible_student_appointments(array $appointments): array {
        return array_values(array_filter($appointments, function (appointment $app) {
            return $this->permissions->can_see_appointment($app);
        }));
    }

    /**
     * The appointments of a slot the user may see, in the slot's order: the teacher-side lists of a slot's students
     * (the slot list of teacherview.php, the other-students tab of viewstudent.php).
     *
     * @param slot $slot
     * @return appointment[] numerically indexed from 0
     */
    public function visible_slot_appointments(slot $slot): array {
        return array_values(array_filter($slot->get_appointments(), function (appointment $app) {
            return $this->permissions->can_see_appointment($app);
        }));
    }

    /**
     * The bookings of a slot the user may see on a student screen, in the slot's order: their own and those of
     * students in their groups ({@see scheduler_permissions::student_visible()}).
     *
     * @param slot $slot
     * @return appointment[] numerically indexed from 0
     */
    public function co_booked_appointments(slot $slot): array {
        return array_values(array_filter($slot->get_appointments(), function (appointment $app) {
            return $this->permissions->student_visible((int) $app->studentid);
        }));
    }

    /**
     * Whether the user may read the confidential teacher note of an appointment: a teacher who may see its slot, on
     * an appointment in their scope ({@see scheduler_permissions::appointment_in_scope()}).
     *
     * @param appointment $app
     * @return bool
     */
    public function can_see_teacher_note(appointment $app): bool {
        if (!$this->permissions->appointment_in_scope($app)) {
            return false;
        }
        return $this->permissions->teacher_can_see_slot($app->get_slot());
    }

    /**
     * Whether a teacher-side list may print the grade of an appointment to the user: the rule of
     * {@see scheduler::can_view_grade_of()}, for lists of many students, plus whoever may edit the grade, whose form
     * shows it. The gradebook is read once for the whole activity.
     *
     * @param appointment $app
     * @return bool
     */
    public function can_view_grade(appointment $app): bool {
        if (!$this->scheduler->uses_grades()) {
            return false;
        }
        $this->hiddengrades ??= $this->has('moodle/grade:viewhidden')
            ? [] : array_flip($this->scheduler->get_students_with_hidden_grade());
        return !array_key_exists((int) $app->studentid, $this->hiddengrades) || $this->permissions->can_edit_grade($app);
    }

    /**
     * Whether the user may see the other students booked into the slot of an appointment they may see: as a teacher
     * who may see the slot, or under the rule of the student screen (seeotherstudentsbooking, and the slot shows its
     * students to everyone or to those booked into it). Never on another student's appointment out of the user's
     * scope ({@see scheduler_permissions::appointment_in_scope()}).
     *
     * @param appointment $app
     * @return bool
     */
    public function can_see_other_students(appointment $app): bool {
        // The student's own booking is theirs to see whoever its teacher is; the list then holds only the students
        // they may see ({@see co_booked_appointments()}).
        if ((int) $app->studentid !== $this->userid && !$this->permissions->appointment_in_scope($app)) {
            return false;
        }
        $slot = $app->get_slot();
        if ($this->permissions->teacher_can_see_slot($slot)) {
            return true;
        }
        if (!$this->has('mod/scheduler:seeotherstudentsbooking')) {
            return false;
        }
        return $slot->visibility == SCHEDULER_VISIBILITY_ALL
            || ($slot->visibility == SCHEDULER_VISIBILITY_SLOT && (int) $app->studentid === $this->userid);
    }

    /**
     * Copy the grade and notes of one appointment to the other appointments of its slot, each field only where the
     * user may edit it on both appointments. An appointment out of the user's scope
     * ({@see scheduler_permissions::appointment_in_scope()}) is not written at all: its save would put back the values
     * loaded with the slot over a change made since.
     *
     * @param appointment $template the appointment just saved
     */
    public function distribute_appointment_data(appointment $template): void {
        $slot = $template->get_slot();
        $scheduler = $slot->get_scheduler();
        foreach ($slot->get_appointments() as $appointment) {
            if ((int) $appointment->id === (int) $template->id) {
                continue;
            }
            if (!$this->permissions->appointment_in_scope($appointment)) {
                continue;
            }

            $grade = $this->permissions->can_edit_grade($template) && $this->permissions->can_edit_grade($appointment);
            if ($grade && $scheduler->uses_grades()) {
                $appointment->grade = $template->grade;
            }

            $notes = $this->permissions->can_edit_notes($template) && $this->permissions->can_edit_notes($appointment);
            if ($notes && $scheduler->uses_appointmentnotes()) {
                $appointment->appointmentnote = $template->appointmentnote;
                $appointment->appointmentnoteformat = $template->appointmentnoteformat;
                $this->copy_file_area('appointmentnote', (int) $template->id, (int) $appointment->id);
            }
            if ($notes && $scheduler->uses_teachernotes()) {
                $appointment->teachernote = $template->teachernote;
                $appointment->teachernoteformat = $template->teachernoteformat;
                $this->copy_file_area('teachernote', (int) $template->id, (int) $appointment->id);
            }

            $appointment->save();
        }
    }

    /**
     * Replace the files of one appointment's note area with copies of another's.
     *
     * @param string $area 'appointmentnote' or 'teachernote'
     * @param int $sourceid appointment id to copy from
     * @param int $targetid appointment id to copy to
     */
    protected function copy_file_area(string $area, int $sourceid, int $targetid): void {
        $fs = get_file_storage();
        $contextid = $this->scheduler->get_context()->id;
        $fs->delete_area_files($contextid, 'mod_scheduler', $area, $targetid);
        foreach ($fs->get_area_files($contextid, 'mod_scheduler', $area, $sourceid, 'id', false) as $file) {
            $fs->create_file_from_storedfile(['itemid' => $targetid], $file);
        }
    }
}
