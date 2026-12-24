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
 * A class for representing a scheduler slot.
 *
 * @package    mod_scheduler
 * @copyright  2011 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler\model;

/**
 * A class for representing a scheduler slot.
 *
 * @copyright  2014 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class slot extends mvc_child_record_model
{
    /**
     * @var mvc_child_list list of appointments in this slot
     */
    protected $appointments;

    /**
     * Retrieve the name of the underlying database table.
     *
     * @return string
     */
    protected function get_table() {
        return 'scheduler_slots';
    }

    /**
     * Create a new slot in a specific scheduler
     *
     * @param scheduler $scheduler
     */
    public function __construct(scheduler $scheduler) {
        parent::__construct();
        $this->data = new \stdClass();
        $this->data->id = 0;
        $this->set_parent($scheduler);
        $this->data->schedulerid = $scheduler->get_id();
        $this->appointments = new mvc_child_list(
            $this,
            'scheduler_appointment',
            'slotid',
            new appointment_factory($this)
        );
    }

    /**
     * Create a scheduler slot from the database.
     *
     * @param int $id
     * @param scheduler $scheduler
     * @return slot
     */
    public static function load_by_id($id, scheduler $scheduler) {
        $slot = new slot($scheduler);
        $slot->load($id);
        return $slot;
    }

    /**
     * Save any changes to the database
     */
    public function save() {
        $this->data->schedulerid = $this->get_parent()->get_id();
        parent::save();
        $this->appointments->save_children();
        $this->update_calendar();
    }

    /**
     * Retrieve the scheduler associated with this slot.
     *
     * @return scheduler the scheduler
     */
    public function get_scheduler() {
        return $this->get_parent();
    }

    /**
     * Return the teacher object
     *
     * @return \stdClass the teacher's user record, or an empty object if the slot has no teacher
     */
    public function get_teacher() {
        global $DB;
        if ($this->data->teacherid) {
            return $DB->get_record('user', ['id' => $this->data->teacherid], '*', MUST_EXIST);
        } else {
            return new \stdClass();
        }
    }

    /**
     * Return the end time of the slot
     *
     * @return int
     */
    public function get_endtime() {
        return $this->data->starttime + $this->data->duration * MINSECS;
    }

    /**
     * Is this slot bookable in its bookable period for students.
     * This checks for the availability time of the slot and for the "guard time" restriction,
     * but not for the number of actually booked appointments.
     *
     * @return boolean
     */
    public function is_in_bookable_period() {
        $available = $this->hideuntil <= time();
        $beforeguardtime = $this->starttime > time() + $this->parent->guardtime;
        return $available && $beforeguardtime;
    }

    /**
     * Is this a group slot (i.e., more than one student is permitted)
     *
     * @return boolean
     */
    public function is_groupslot() {
        return (bool) !($this->data->exclusivity == 1);
    }


    /**
     * Count the number of appointments in this slot
     *
     * @return int
     */
    public function get_appointment_count() {
        return $this->appointments->get_child_count();
    }

    /**
     * Get the appointment in this slot for a specific student, or null if the student doesn't have one.
     *
     * @param int $studentid the id number of the student in question
     * @return appointment|null the appointment for the specified student
     */
    public function get_student_appointment($studentid) {
        $studapp = null;
        foreach ($this->get_appointments() as $app) {
            if ($app->studentid == $studentid) {
                $studapp = $app;
                break;
            }
        }

        return $studapp;
    }


    /**
     * Has the slot been attended?
     *
     * @return boolean
     */
    public function is_attended() {
        $isattended = false;
        foreach ($this->appointments->get_children() as $app) {
            $isattended = $isattended || $app->attended;
        }

        return $isattended;
    }

    /**
     * Has the slot been booked by a specific student?
     *
     * @param mixed $studentid
     * @return boolean
     */
    public function is_booked_by_student($studentid) {
        $result = false;
        foreach ($this->get_appointments() as $appointment) {
            $result = $result || $appointment->studentid == $studentid;
        }

        return $result;
    }

    /**
     * Count the remaining free appointments in this slot
     *
     * @return int the number of free places, never below 0; -1 if the slot has no limit
     */
    public function count_remaining_appointments() {
        if ($this->exclusivity == 0) {
            return -1;
        } else {
            $rem = $this->exclusivity - $this->get_appointment_count();
            if ($rem < 0) {
                $rem = 0;
            }

            return $rem;
        }
    }

    /**
     * Get an appointment by ID
     *
     * @param int $id
     * @return appointment|null null if the appointment is not in this slot
     */
    public function get_appointment($id) {
        return $this->appointments->get_child_by_id($id);
    }

    /**
     * Get an array of all appointments
     *
     * @param mixed $userfilter array of student ids to keep; null or empty for all appointments
     * @return array appointment objects, numerically indexed from 0
     */
    public function get_appointments($userfilter = null) {
        $apps = $this->appointments->get_children();
        if ($userfilter) {
            foreach ($apps as $key => $app) {
                if (!in_array($app->studentid, $userfilter)) {
                    unset($apps[$key]);
                }
            }
        }

        return array_values($apps);
    }

    /**
     * Create a new appointment relating to this slot.
     *
     * @return appointment
     */
    public function create_appointment() {
        return $this->appointments->create_child();
    }

    /**
     * Remove an appointment from this slot.
     *
     * @param appointment $app
     */
    public function remove_appointment(appointment $app) {
        $this->appointments->remove_child($app);
    }

    /**
     * Delete this slot with its appointments, calendar events, slot note files and generated course group.
     *
     * The course group is deleted only when no other slot refers to it.
     */
    public function delete() {
        global $DB;

        // Cleared first, so that each appointment's deletion finds no teacher event to rewrite.
        $this->clear_calendar();
        $this->appointments->delete_children();
        $fs = get_file_storage();
        $fs->delete_area_files($this->get_scheduler()->get_context()->id, 'mod_scheduler', 'slotnote', $this->get_id());
        $coursegroupid = (int) $DB->get_field('scheduler_slots', 'coursegroupid', ['id' => $this->get_id()]);
        parent::delete();
        \mod_scheduler\course_group_helper::delete_unreferenced_group($coursegroupid, (int) $this->get_scheduler()->courseid);
    }

    /**
     * Delete all appointments in this slot.
     */
    public function delete_all_appointments() {
        $this->clear_calendar();
        $this->appointments->delete_children();
    }

    /**
     * Remove a student whose appointment was deleted from this slot's calendar events.
     *
     * Deletes the student's own event and, when the teacher's event exists, rewrites it without the student.
     * Called by {@see appointment::delete()}, so that every deletion path, including those that do not save the
     * slot afterwards (the privacy API), leaves no event naming the student.
     *
     * @param int $studentid
     */
    public function remove_student_from_calendar(int $studentid): void {
        global $DB;

        if (!$this->get_id()) {
            return;
        }

        $DB->delete_records('event', $this->event_conditions($this->get_student_eventtype()) + ['userid' => $studentid]);
        if ($DB->record_exists('event', $this->event_conditions($this->get_teacher_eventtype()))) {
            $this->update_calendar([$studentid], [$studentid]);
        }
    }

    /**
     * Write the calendar events of students just booked, and the teacher's event with them.
     *
     * The other students' events are left alone: a booking says nothing new to them, and it is made while the activity's
     * booking lock is held.
     *
     * @param int[] $studentids
     */
    public function add_students_to_calendar(array $studentids): void {
        $this->update_calendar([], $studentids);
    }


    /*
     * The event code is SSstu (for a student event) or SSsup (for a teacher event).
     * then the id of the scheduler slot that it belongs to,
     * in a colon delimited string.
     * This allows for slot ids of at most 14 digits.
     */

    /**
     * Get the id string for teacher events in this slot
     * @return string
     */
    private function get_teacher_eventtype() {
        $slotid = $this->get_id();
        return "SSsup:{$slotid}";
    }

    /**
     * Get the id string for student events in this slot
     * @return string
     */
    private function get_student_eventtype() {
        $slotid = $this->get_id();
        return "SSstu:{$slotid}";
    }

    /**
     * The conditions that find this slot's events of one type.
     *
     * The activity is one of them: core restores an activity's events with the type they had, so another activity may
     * hold events that carry this slot's id.
     *
     * @param string $eventtype
     * @return array
     */
    private function event_conditions(string $eventtype): array {
        return ['modulename' => 'scheduler', 'instance' => $this->get_parent_id(), 'eventtype' => $eventtype];
    }

    /**
     * Remove all calendar events related to this slot from the DB
     *
     * @uses $DB
     */
    private function clear_calendar() {
        global $DB;
        $DB->delete_records('event', $this->event_conditions($this->get_teacher_eventtype()));
        $DB->delete_records('event', $this->event_conditions($this->get_student_eventtype()));
    }

    /**
     * Write this slot's calendar events again from its bookings, whatever is stored now; a slot without a booking or
     * whose teacher no longer exists is left with none.
     */
    public function rebuild_calendar(): void {
        global $DB;

        $this->clear_calendar();
        if ($this->get_appointment_count() > 0 && $DB->record_exists('user', ['id' => $this->teacherid])) {
            $this->update_calendar();
        }
    }

    /**
     * Update calendar events related to this slot
     *
     * @param int[] $excludedstudentids students whose appointment was deleted but may still be in the loaded list
     * @param int[]|null $onlystudentids write the events of these students and the teacher's only; null for everybody's
     * @uses $DB
     */
    private function update_calendar(array $excludedstudentids = [], ?array $onlystudentids = null) {

        global $DB;

        $scheduler = $this->get_parent();

        $myappointments = $this->appointments->get_children();

        $keepattendedincalendar = (bool) get_config('mod_scheduler', 'keepattendedincalendar');

        $studentids = [];
        foreach ($myappointments as $appointment) {
            if (in_array((int) $appointment->studentid, $excludedstudentids, true)) {
                continue;
            }

            // Attended appointments leave the calendar unless the admin setting keepattendedincalendar
            // (off by default) keeps them.
            if ($keepattendedincalendar || !$appointment->is_attended()) {
                $studentids[] = $appointment->studentid;
            }
        }

        $teacher = $DB->get_record('user', ['id' => $this->teacherid]);
        $students = $DB->get_records_list('user', 'id', $studentids);
        $studentnames = [];
        foreach ($students as $student) {
            $studentnames[] = fullname($student);
        }

        $schedulername = $scheduler->get_name(true);
        $schedulerdescription = $scheduler->get_intro();

        $slotid = $this->get_id();
        $courseid = $scheduler->get_courseid();

        $baseevent = new \stdClass();
        $baseevent->description = "$schedulername<br/><br/>"
                                     . format_module_intro('scheduler', $scheduler, $scheduler->get_cmid(), false);
        $baseevent->format = FORMAT_HTML;
        $baseevent->modulename = 'scheduler';
        $baseevent->courseid = 0;
        $baseevent->instance = $this->get_parent_id();
        $baseevent->timestart = $this->starttime;
        $baseevent->timeduration = $this->duration * MINSECS;
        $baseevent->visible = 1;

        // Update student events.

        $studentevent = clone($baseevent);
        $studenteventname = get_string('meetingwith', 'scheduler') . ' ' . $scheduler->get_teacher_name(false) . ', ' .
            fullname($teacher);
        $studentevent->name = shorten_text($studenteventname, 200);

        $this->update_calendar_events($this->get_student_eventtype(), $studentids, $studentevent, $onlystudentids);

        // Update teacher events.

        $teacherids = [];
        $teacherevent = clone($baseevent);
        if (count($studentids) > 0) {
            $teacherids[] = $teacher->id;
            if (count($studentids) > 1) {
                $teachereventname = get_string('meetingwithplural', 'scheduler') . ' ' .
                                get_string('students', 'scheduler') . ', ' . implode(', ', $studentnames);
            } else {
                $teachereventname = get_string('meetingwith', 'scheduler') . ' ' .
                                get_string('student', 'scheduler') . ', ' . $studentnames[0];
            }

            $teacherevent->name = shorten_text($teachereventname, 200);
        }

        $this->update_calendar_events($this->get_teacher_eventtype(), $teacherids, $teacherevent);
    }

    /**
     * Update a certain type of calendar events related to this slot.
     *
     * Updates or creates an event for each user in $userids and deletes the events of any other user. An event that
     * already says the same is not written.
     *
     * @param string $eventtype
     * @param array $userids users to assign to the event
     * @param \stdClass $eventdata details of the event
     * @param int[]|null $onlyuserids leave the events of everybody else alone; null for no restriction
     */
    private function update_calendar_events($eventtype, array $userids, \stdClass $eventdata, ?array $onlyuserids = null) {

        global $CFG, $DB;
        require_once($CFG->dirroot . '/calendar/lib.php');

        $eventdata->eventtype = $eventtype;

        $existingevents = $DB->get_records('event', $this->event_conditions($eventtype));
        if ($onlyuserids !== null) {
            $userids = array_intersect($userids, $onlyuserids);
            $existingevents = array_filter($existingevents, fn($event) => in_array($event->userid, $onlyuserids));
        }
        $handledevents = [];
        $handledusers = [];

        // Update existing calendar events.
        foreach ($existingevents as $eventid => $existingdata) {
            if (in_array($existingdata->userid, $userids)) {
                $eventdata->userid = $existingdata->userid;
                if (array_diff_assoc(array_map('strval', (array) $eventdata), array_map('strval', (array) $existingdata))) {
                    $calendarevent = \calendar_event::load($existingdata);
                    $calendarevent->update($eventdata, false);
                }
                $handledevents[] = $eventid;
                $handledusers[] = $existingdata->userid;
            }
        }

        // Add new calendar events.
        foreach ($userids as $userid) {
            if (!in_array($userid, $handledusers)) {
                $thisevent = clone($eventdata);
                $thisevent->userid = $userid;
                \calendar_event::create($thisevent, false);
            }
        }

        // Remove old, obsolete calendar events.
        foreach ($existingevents as $eventid => $existingdata) {
            if (!in_array($eventid, $handledevents)) {
                $calendarevent = \calendar_event::load($existingdata);
                $calendarevent->delete();
            }
        }
    }
}
