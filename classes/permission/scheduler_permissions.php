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
 * Permission checks for the scheduler module.
 *
 * @package    mod_scheduler
 * @copyright  2019 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler\permission;

/**
 * The scheduler's rules for who may see and edit slots and appointments.
 *
 * @copyright  2019 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_permissions extends permissions_manager
{
    /** @var int[]|null|false the user's group restriction once read ({@see get_group_restriction()}), false before */
    protected $grouprestriction = false;

    /** @var bool[] whether each teacher is in the user's scope, keyed by teacher id, once read */
    protected $teachersinscope = [];

    /** @var bool[] whether each student is a member of the user's restriction, keyed by student id, once read */
    protected $studentsinscope = [];

    /**
     * scheduler_permissions constructor.
     *
     * @param \context $context
     * @param int $userid
     */
    public function __construct(\context $context, $userid) {
        parent::__construct('mod_scheduler', $context, $userid);
    }

    /**
     * Whether the user may see a slot in the teacher view.
     *
     * Any slot in the user's scope ({@see slot_in_scope()}) with manageallappointments or canseeotherteachersbooking;
     * their own slots with manage or attend.
     *
     * @param \mod_scheduler\model\slot $slot
     * @return bool
     */
    public function teacher_can_see_slot(\mod_scheduler\model\slot $slot) {
        if ($this->has_any_capability(['manageallappointments', 'canseeotherteachersbooking'])) {
            return $this->slot_in_scope($slot);
        } else if ($this->has_any_capability(['manage', 'attend'])) {
            return $this->userid == $slot->teacherid;
        } else {
            return false;
        }
    }

    /**
     * Whether the user may edit a slot: any slot in the user's scope ({@see slot_in_scope()}) whose bookings are all in
     * it too ({@see all_appointments_in_scope()}) with manageallappointments, their own slots with manage.
     *
     * @param \mod_scheduler\model\slot $slot
     * @return bool
     */
    public function can_edit_slot(\mod_scheduler\model\slot $slot) {
        if ($this->has_capability('manageallappointments') && $this->slot_in_scope($slot)) {
            // Another teacher's slot holding a booking out of the user's scope is answered as a slot out of scope: its
            // edit form, revocation and deletion would reach that booking. The user's own slots are never bounded.
            return $this->all_appointments_in_scope($slot);
        } else if ($this->has_capability('manage')) {
            return $this->userid == $slot->teacherid;
        } else {
            return false;
        }
    }

    /**
     * Whether the user may edit at least their own slots.
     *
     * @return bool
     */
    public function can_edit_own_slots() {
        return $this->has_any_capability(['manage', 'manageallappointments']);
    }

    /**
     * Whether the user may edit the slots of every teacher.
     *
     * @return bool
     */
    public function can_edit_all_slots() {
        return $this->has_capability('manageallappointments');
    }

    /**
     * Whether the user may see the slots of every teacher.
     *
     * @return bool
     */
    public function can_see_all_slots() {
        return $this->has_any_capability(['manageallappointments', 'canseeotherteachersbooking']);
    }

    /**
     * Whether the user may see an appointment.
     *
     * Any appointment in the user's scope ({@see appointment_in_scope()}) with manageallappointments or
     * canseeotherteachersbooking; the slot's teacher with attend; the appointment's student with appoint.
     *
     * @param \mod_scheduler\model\appointment $app
     * @return bool
     */
    public function can_see_appointment(\mod_scheduler\model\appointment $app) {
        if (
            $this->has_any_capability(['manageallappointments', 'canseeotherteachersbooking'])
            && $this->appointment_in_scope($app)
        ) {
            return true;
        } else if ($this->has_capability('attend') && $this->userid == $app->get_slot()->teacherid) {
            return true;
        } else if ($this->has_capability('appoint') && $this->userid == $app->studentid) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * Whether the user may edit the grade of an appointment.
     *
     * Any appointment in the user's scope ({@see appointment_in_scope()}) with manageallappointments or
     * editallgrades. The slot's teacher while they hold manage or attend.
     *
     * @param \mod_scheduler\model\appointment $app
     * @return bool
     */
    public function can_edit_grade(\mod_scheduler\model\appointment $app) {
        if (
            $this->has_any_capability(['manageallappointments', 'editallgrades'])
            && $this->appointment_in_scope($app)
        ) {
            return true;
        } else {
            return $this->has_any_capability(['manage', 'attend']) && $this->userid == $app->get_slot()->teacherid;
        }
    }

    /**
     * Whether the user may mark an appointment as attended or not.
     *
     * Any appointment in the user's scope ({@see appointment_in_scope()}) with manageallappointments or
     * editallattended. The slot's teacher while they hold manage or attend.
     *
     * @param \mod_scheduler\model\appointment $app
     * @return bool
     */
    public function can_edit_attended(\mod_scheduler\model\appointment $app) {
        if (
            $this->has_any_capability(['manageallappointments', 'editallattended'])
            && $this->appointment_in_scope($app)
        ) {
            return true;
        } else {
            return $this->has_any_capability(['manage', 'attend']) && $this->userid == $app->get_slot()->teacherid;
        }
    }

    /**
     * Whether the user may edit the notes of an appointment.
     *
     * Any appointment in the user's scope ({@see appointment_in_scope()}) with manageallappointments or
     * editallnotes. The slot's teacher while they hold manage or attend.
     *
     * @param \mod_scheduler\model\appointment $app
     * @return bool
     */
    public function can_edit_notes(\mod_scheduler\model\appointment $app) {
        if (
            $this->has_any_capability(['manageallappointments', 'editallnotes'])
            && $this->appointment_in_scope($app)
        ) {
            return true;
        } else {
            return $this->has_any_capability(['manage', 'attend']) && $this->userid == $app->get_slot()->teacherid;
        }
    }

    /**
     * The groups that bound what the user sees of other users in this activity: null when nothing bounds it (the
     * activity is not in separate groups mode, or the user may access all groups), else the ids of the user's own
     * groups in the activity's grouping, possibly none.
     *
     * In separate groups mode core reports the active group as 0 ("all") to a user who is in no group, and leaves the
     * restriction to the module (groups_get_activity_group()); this is that restriction, the one source of
     * {@see \mod_scheduler\local\teacher\rules::get_group_restriction()}, of {@see slot_in_scope()} and of
     * {@see appointment_in_scope()}.
     *
     * @return int[]|null
     * @throws \coding_exception when the permissions were not built in an activity's context
     */
    public function get_group_restriction(): ?array {
        if ($this->grouprestriction === false) {
            $this->grouprestriction = $this->read_group_restriction();
        }
        return $this->grouprestriction;
    }

    /**
     * Read the group restriction from the course module and the user's groups.
     *
     * @return int[]|null see {@see get_group_restriction()}
     * @throws \coding_exception when the permissions were not built in an activity's context
     */
    protected function read_group_restriction(): ?array {
        if ($this->context->contextlevel != CONTEXT_MODULE) {
            throw new \coding_exception('The scheduler permissions need the context of the activity.');
        }
        $cm = get_coursemodule_from_id('scheduler', $this->context->instanceid, 0, false, MUST_EXIST);
        if (
            groups_get_activity_groupmode($cm) != SEPARATEGROUPS
            || self::holds('moodle/site:accessallgroups', $this->context, (int) $this->userid)
        ) {
            return null;
        }
        $groups = groups_get_all_groups($cm->course, $this->userid, $cm->groupingid);
        return array_map('intval', array_keys($groups));
    }

    /**
     * Whether a teacher's slots are in the user's scope: the user's own, every teacher's when nothing bounds the user
     * ({@see get_group_restriction()} is null), else those of a teacher who is a member of one of the user's groups.
     *
     * This is the scope of the teacher's slot list (teacherview.php lists the slots of the teachers of the active
     * group): a slot in scope is shown with the bookings in scope ({@see appointment_in_scope()}), and a slot out of
     * scope is reached by no direct id.
     *
     * @param int $teacherid
     * @return bool
     */
    public function teacher_in_scope(int $teacherid): bool {
        global $DB;

        if ($teacherid === (int) $this->userid) {
            return true;
        }
        $restriction = $this->get_group_restriction();
        if ($restriction === null) {
            return true;
        }
        if (!$restriction) {
            return false;
        }
        if (!array_key_exists($teacherid, $this->teachersinscope)) {
            [$insql, $params] = $DB->get_in_or_equal($restriction, SQL_PARAMS_NAMED, 'scopegrp');
            $params['teacherid'] = $teacherid;
            $this->teachersinscope[$teacherid] = $DB->record_exists_select(
                'groups_members',
                "userid = :teacherid AND groupid $insql",
                $params
            );
        }
        return $this->teachersinscope[$teacherid];
    }

    /**
     * Whether a slot is in the user's scope: its teacher is ({@see teacher_in_scope()}).
     *
     * @param \mod_scheduler\model\slot $slot
     * @return bool
     */
    public function slot_in_scope(\mod_scheduler\model\slot $slot): bool {
        return $this->teacher_in_scope((int) $slot->teacherid);
    }

    /**
     * Whether an appointment is in the user's scope: one of the user's own slot, any when
     * nothing bounds the user ({@see get_group_restriction()} is null), else one of a slot in scope
     * ({@see slot_in_scope()}) whose student is a member of one of the user's groups.
     *
     * A teacher who belongs to several groups holds the bookings of students of each in one slot: the slot is in the
     * scope of a user who shares one group with the teacher, its other groups' students are not. This is core's rule
     * in separate groups mode (by student membership), the one the export, the overview and the statistics apply.
     * A booking of the user as student is not an exception here: seeing it is the student branch of
     * {@see can_see_appointment()}, and editing it needs the slot in scope like any other.
     *
     * @param \mod_scheduler\model\appointment $app
     * @return bool
     */
    public function appointment_in_scope(\mod_scheduler\model\appointment $app): bool {
        $slot = $app->get_slot();
        $userid = (int) $this->userid;
        if ((int) $slot->teacherid === $userid) {
            return true;
        }
        $restriction = $this->get_group_restriction();
        if ($restriction === null) {
            return true;
        }
        return $this->slot_in_scope($slot) && $this->student_in_scope((int) $app->studentid);
    }

    /**
     * Whether every appointment of a slot is in the user's scope ({@see appointment_in_scope()}); true for a slot with
     * no appointment.
     *
     * @param \mod_scheduler\model\slot $slot
     * @return bool
     */
    public function all_appointments_in_scope(\mod_scheduler\model\slot $slot): bool {
        foreach ($slot->get_appointments() as $app) {
            if (!$this->appointment_in_scope($app)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether the user may see another student's booking on a student screen (the co-booked students of a slot the
     * user booked or may book): always their own; any student when nothing bounds the user
     * ({@see get_group_restriction()} is null); else a member of one of the user's groups, the rule of
     * {@see appointment_in_scope()} without the slot's teacher, whom a student does not choose by group.
     *
     * @param int $studentid
     * @return bool
     */
    public function student_visible(int $studentid): bool {
        if ($studentid === (int) $this->userid || $this->get_group_restriction() === null) {
            return true;
        }
        return $this->student_in_scope($studentid);
    }

    /**
     * Whether a student is a member of one of the groups of the user's restriction ({@see get_group_restriction()}),
     * by the membership rule the export and the overview share
     * ({@see \mod_scheduler\local\teacher\rules::filter_users_in_groups()}).
     *
     * @param int $studentid
     * @return bool
     */
    protected function student_in_scope(int $studentid): bool {
        if (!array_key_exists($studentid, $this->studentsinscope)) {
            $kept = \mod_scheduler\local\teacher\rules::filter_users_in_groups([$studentid], $this->get_group_restriction());
            $this->studentsinscope[$studentid] = $kept !== [];
        }
        return $this->studentsinscope[$studentid];
    }
}
