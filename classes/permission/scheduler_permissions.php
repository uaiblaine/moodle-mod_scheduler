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
     * Any slot with manageallappointments or canseeotherteachersbooking; their own slots with manage or attend.
     *
     * @param \mod_scheduler\model\slot $slot
     * @return bool
     */
    public function teacher_can_see_slot(\mod_scheduler\model\slot $slot) {
        if ($this->has_any_capability(['manageallappointments', 'canseeotherteachersbooking'])) {
            return true;
        } else if ($this->has_any_capability(['manage', 'attend'])) {
            return $this->userid == $slot->teacherid;
        } else {
            return false;
        }
    }

    /**
     * Whether the user may edit a slot: any slot with manageallappointments, their own slots with manage.
     *
     * @param \mod_scheduler\model\slot $slot
     * @return bool
     */
    public function can_edit_slot(\mod_scheduler\model\slot $slot) {
        if ($this->has_capability('manageallappointments')) {
            return true;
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
     * Any appointment with manageallappointments or canseeotherteachersbooking; the slot's teacher with attend;
     * the appointment's student with appoint.
     *
     * @param \mod_scheduler\model\appointment $app
     * @return bool
     */
    public function can_see_appointment(\mod_scheduler\model\appointment $app) {
        if ($this->has_any_capability(['manageallappointments', 'canseeotherteachersbooking'])) {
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
     * Any appointment with manageallappointments or editallgrades. The slot's teacher while they
     * hold manage or attend.
     *
     * @param \mod_scheduler\model\appointment $app
     * @return bool
     */
    public function can_edit_grade(\mod_scheduler\model\appointment $app) {
        if ($this->has_any_capability(['manageallappointments', 'editallgrades'])) {
            return true;
        } else {
            return $this->has_any_capability(['manage', 'attend']) && $this->userid == $app->get_slot()->teacherid;
        }
    }

    /**
     * Whether the user may mark an appointment as attended or not.
     *
     * Any appointment with manageallappointments or editallattended. The slot's teacher while they
     * hold manage or attend.
     *
     * @param \mod_scheduler\model\appointment $app
     * @return bool
     */
    public function can_edit_attended(\mod_scheduler\model\appointment $app) {
        if ($this->has_any_capability(['manageallappointments', 'editallattended'])) {
            return true;
        } else {
            return $this->has_any_capability(['manage', 'attend']) && $this->userid == $app->get_slot()->teacherid;
        }
    }

    /**
     * Whether the user may edit the notes of an appointment.
     *
     * Any appointment with manageallappointments or editallnotes. The slot's teacher while they
     * hold manage or attend.
     *
     * @param \mod_scheduler\model\appointment $app
     * @return bool
     */
    public function can_edit_notes(\mod_scheduler\model\appointment $app) {
        if ($this->has_any_capability(['manageallappointments', 'editallnotes'])) {
            return true;
        } else {
            return $this->has_any_capability(['manage', 'attend']) && $this->userid == $app->get_slot()->teacherid;
        }
    }
}
