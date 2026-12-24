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
 * Student-side booking and cancellation.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler\local;

use mod_scheduler\model\scheduler;
use mod_scheduler\permission\permissions_manager;
use mod_scheduler\model\slot;

/**
 * Student-side booking, cancellation and edit of a booking: the rules and the writes of the student page's actions.
 *
 * Bookings, cancellations and edits of one activity are serialised by a core lock, so the free places of a slot,
 * the student's booking limit and a booking's attended flag are read and written as one step on every web node.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class booking {
    /** @var int seconds a booking waits for another booking of the same activity to finish */
    const LOCK_TIMEOUT = 5;

    /**
     * Refuse a slot the student could not book; used before the booking form of a slot is shown.
     *
     * A slot that is full is accepted here: the booking itself reports it.
     *
     * @param scheduler $scheduler
     * @param slot $slot
     * @param int $userid
     * @throws \moodle_exception nopermissions
     */
    public static function require_slot_bookable(scheduler $scheduler, slot $slot, int $userid): void {
        if (!$scheduler->is_slot_available_to_student($slot, $userid, true)) {
            throw new \moodle_exception('nopermissions', 'error', '', get_string('bookaslot', 'scheduler'));
        }
    }

    /**
     * Book a slot for a student, or for the available students of one of the student's groups.
     *
     * Every check runs under the activity's booking lock, on the slot and appointments read inside it, before
     * anything is written. The teacher is notified after the lock is released.
     *
     * @param scheduler $scheduler
     * @param int $slotid
     * @param int $userid the student who books
     * @param int $groupid group to book for; 0 books $userid alone; a negative value (no group chosen) is refused
     * @param \scheduler_booking_form|null $mform booking form whose data is saved with the appointment of $userid
     * @param \stdClass|null $formdata the submitted form data
     * @return string an error message for the student when the slot or the booking limit does not allow
     *         the booking (nothing is written then); an empty string when booked
     * @throws \moodle_exception bookinglocktimeout when another booking holds the lock; bookingnotopen;
     *         nopermissions when the slot is not one the student could book or the group is not theirs;
     *         error when the requested kind of booking is not enabled
     */
    public static function book(
        scheduler $scheduler,
        int $slotid,
        int $userid,
        int $groupid,
        ?\scheduler_booking_form $mform = null,
        ?\stdClass $formdata = null
    ): string {
        $lock = self::get_lock($scheduler);
        try {
            [$errormessage, $slot, $booked] = self::book_locked($scheduler, $slotid, $userid, $groupid, $mform, $formdata);
        } finally {
            $lock->release();
        }

        if ($errormessage === '') {
            self::notify_teacher($scheduler, $slot, $booked, 'applied');
        }

        return $errormessage;
    }

    /**
     * The decision and the writes of {@see book()}, run while the booking lock is held.
     *
     * @param scheduler $scheduler
     * @param int $slotid
     * @param int $userid
     * @param int $groupid
     * @param \scheduler_booking_form|null $mform
     * @param \stdClass|null $formdata
     * @return array [error message or '', the slot, the created appointments]
     * @throws \moodle_exception see {@see book()}
     */
    private static function book_locked(
        scheduler $scheduler,
        int $slotid,
        int $userid,
        int $groupid,
        ?\scheduler_booking_form $mform,
        ?\stdClass $formdata
    ): array {
        global $DB;

        permissions_manager::require_holds('mod/scheduler:appoint', $scheduler->get_context(), $userid);

        $slot = $scheduler->get_slot($slotid);

        if (!$scheduler->is_booking_open()) {
            throw new \moodle_exception('bookingnotopen', 'scheduler');
        }

        // Full slots pass here, so that a place taken since the page was built gets the message below.
        self::require_slot_bookable($scheduler, $slot, $userid);

        $userstobook = [$userid];
        if ($groupid > 0) {
            if (!$scheduler->is_group_scheduling_enabled()) {
                throw new \moodle_exception('error');
            }

            $mygroups = groups_get_all_groups($scheduler->courseid, $userid, $scheduler->bookingrouping, 'g.id');
            if (!array_key_exists($groupid, $mygroups)) {
                throw new \moodle_exception('nopermissions', 'error', '', get_string('bookaslot', 'scheduler'));
            }

            $userstobook = array_keys($scheduler->get_available_students($groupid));
        } else if ($groupid == 0) {
            if (!$scheduler->is_individual_scheduling_enabled()) {
                throw new \moodle_exception('error');
            }
        } else {
            // Group scheduling enabled but no group selected.
            throw new \moodle_exception('error');
        }

        if ($groupid > 0) {
            $groupalreadybooked = $scheduler->has_slots_booked_for_group(
                $groupid,
                false,
                $scheduler->schedulermode === 'onetime'
            );
            $bookinglimit = $groupalreadybooked ? 0 : 1;
        } else {
            $bookinglimit = $scheduler->count_bookable_appointments($userid, false);
        }

        if ($bookinglimit == 0) {
            return [get_string('selectedtoomany', 'scheduler', $bookinglimit), $slot, []];
        }

        // Leave out students who already have an appointment in this slot.
        $existingstudents = [];
        foreach ($slot->get_appointments() as $app) {
            $existingstudents[] = $app->studentid;
        }

        $userstobook = array_diff($userstobook, $existingstudents);
        if (!$userstobook) {
            return [get_string('groupalreadyinslot', 'scheduler'), $slot, []];
        }

        $remaining = $slot->count_remaining_appointments();
        // Too few places left for those still to book; -1 means the slot has no limit.
        if ($remaining >= 0 && $remaining < count($userstobook)) {
            $key = $groupid > 0 ? 'notenoughplaces' : 'slot_is_just_in_use';
            return [get_string($key, 'scheduler'), $slot, []];
        }

        $booked = [];
        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($userstobook as $studentid) {
                $appointment = $slot->create_appointment();
                $appointment->studentid = $studentid;
                $appointment->bookinggroupid = max($groupid, 0);
                $appointment->attended = 0;
                $appointment->timecreated = time();
                $appointment->timemodified = time();
                $appointment->save();

                if (($studentid == $userid) && $mform) {
                    $mform->save_booking_data($formdata, $appointment);
                }

                $booked[] = $appointment;
            }

            $slot->add_students_to_calendar($userstobook);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        foreach ($booked as $appointment) {
            \mod_scheduler\event\booking_added::create_from_slot($slot)->trigger();
        }

        return ['', $slot, $booked];
    }

    /**
     * Cancel the student's own booking of a slot, or their group's booking.
     *
     * Runs under the activity's booking lock: the appointments and their attended flags are read inside it, so a
     * booking another request cancelled just before is not cancelled again (nothing is returned, no event or
     * notification is sent), and attendance marked just before refuses the cancellation.
     *
     * @param scheduler $scheduler
     * @param int $slotid
     * @param int $userid the student who cancels
     * @param int $groupid the group whose booking is cancelled, or 0 for the student's own
     * @return \stdClass[] the data of the cancelled appointments; empty when there was nothing left to cancel
     * @throws \moodle_exception bookinglocktimeout when another booking holds the lock; bookingnotopen;
     *         required_capability_exception unless the student holds mod/scheduler:appoint (a lapsed enrolment
     *         included); nopermissions when the slot is past its bookable period, the group is not the student's,
     *         or an appointment to cancel has been marked attended
     */
    public static function cancel(scheduler $scheduler, int $slotid, int $userid, int $groupid): array {
        $lock = self::get_lock($scheduler);
        try {
            [$slot, $cancelled] = self::cancel_locked($scheduler, $slotid, $userid, $groupid);
        } finally {
            $lock->release();
        }

        if ($cancelled) {
            self::notify_teacher($scheduler, $slot, $cancelled, 'cancelled');
        }

        return $cancelled;
    }

    /**
     * The decision and the deletions of {@see cancel()}, run while the booking lock is held.
     *
     * @param scheduler $scheduler
     * @param int $slotid
     * @param int $userid
     * @param int $groupid
     * @return array [the slot, the data of the cancelled appointments]
     * @throws \moodle_exception see {@see cancel()}
     */
    private static function cancel_locked(scheduler $scheduler, int $slotid, int $userid, int $groupid): array {
        permissions_manager::require_holds('mod/scheduler:appoint', $scheduler->get_context(), $userid);

        $slot = $scheduler->get_slot($slotid);

        if (!$scheduler->is_booking_open()) {
            throw new \moodle_exception('bookingnotopen', 'scheduler');
        }

        if (!$slot->is_in_bookable_period()) {
            throw new \moodle_exception('nopermissions', 'error', '', get_string('cancelbooking', 'scheduler'));
        }

        $appointmentstocancel = [];

        if ($groupid > 0) {
            $mygroups = groups_get_all_groups($scheduler->courseid, $userid, $scheduler->bookingrouping, 'g.id');
            if (!array_key_exists($groupid, $mygroups)) {
                throw new \moodle_exception('nopermissions', 'error', '', get_string('cancelbooking', 'scheduler'));
            }

            $groupmembers = $scheduler->get_available_students($groupid);

            foreach ($slot->get_appointments() as $appointment) {
                $bookinggroupid = (int) $appointment->bookinggroupid;

                // Appointments that existed before bookinggroupid was added carry -1 (upgrade step 2026092200):
                // they count as the group's when the student is a member.
                $islegacygroupbooking = $bookinggroupid === -1
                        && isset($groupmembers[$appointment->studentid]);

                if ($bookinggroupid === $groupid || $islegacygroupbooking) {
                    $appointmentstocancel[] = $appointment;
                }
            }
        } else {
            $appointment = $slot->get_student_appointment($userid);

            if ($appointment && self::is_booked_for($scheduler, $appointment, 0)) {
                $appointmentstocancel[] = $appointment;
            }
        }

        // The page offers cancelling only for unattended bookings; an attended one keeps its record.
        foreach ($appointmentstocancel as $appointment) {
            if ($appointment->is_attended()) {
                throw new \moodle_exception('nopermissions', 'error', '', get_string('cancelbooking', 'scheduler'));
            }
        }

        $cancelled = [];
        foreach ($appointmentstocancel as $appointment) {
            $appointmentdata = $appointment->get_data();
            $scheduler->delete_appointment($appointment->id);
            \mod_scheduler\event\booking_removed::create_from_slot($slot, $appointmentdata)->trigger();
            $cancelled[] = $appointmentdata;
        }

        return [$slot, $cancelled];
    }

    /**
     * Whether a student's own booking was made for the group they chose on the page, or for themselves: what
     * {@see cancel()} cancels, and what the page offers "Cancel booking" for.
     *
     * A booking from before groups were recorded (-1) counts as both. With group booking turned off nobody can choose a
     * group any more, so each student cancels their own appointment of a group's booking; while the appointment of one
     * member stays, the group still counts as booked ({@see scheduler::has_slots_booked_for_group()}).
     *
     * @param scheduler $scheduler
     * @param \mod_scheduler\model\appointment $appointment the student's own appointment
     * @param int $groupid a group of the student, or 0 for the student alone
     * @return bool
     */
    public static function is_booked_for(
        scheduler $scheduler,
        \mod_scheduler\model\appointment $appointment,
        int $groupid
    ): bool {
        $bookinggroupid = (int) $appointment->bookinggroupid;
        return $bookinggroupid === $groupid || $bookinggroupid === -1 || !$scheduler->is_group_scheduling_enabled();
    }

    /**
     * Refuse a booking the student may not edit; used before the edit form of a booking is shown and again when
     * its data is saved.
     *
     * The student page offers editing only for the student's own unattended bookings of a slot still in its
     * bookable period, while booking is open and the activity collects student data.
     *
     * @param scheduler $scheduler
     * @param int $appointmentid
     * @param int $userid the student who edits
     * @return array [the slot, the appointment], read from the database
     * @throws \moodle_exception required_capability_exception unless the student holds mod/scheduler:appoint;
     *         bookingnotopen; error when the activity collects no student data; nopermissions when the booking is
     *         not the student's, the slot is past its bookable period, or the booking has been marked attended
     */
    public static function require_booking_editable(scheduler $scheduler, int $appointmentid, int $userid): array {
        permissions_manager::require_holds('mod/scheduler:appoint', $scheduler->get_context(), $userid);

        if (!$scheduler->is_booking_open()) {
            throw new \moodle_exception('bookingnotopen', 'scheduler');
        }

        if (!$scheduler->uses_studentdata()) {
            throw new \moodle_exception('error');
        }

        [$slot, $appointment] = $scheduler->get_slot_appointment($appointmentid);

        if (
            !$appointment
            || (int) $appointment->studentid !== $userid
            || !$slot->is_in_bookable_period()
            || $appointment->is_attended()
        ) {
            throw new \moodle_exception('nopermissions', 'error', '', get_string('editbooking', 'scheduler'));
        }

        return [$slot, $appointment];
    }

    /**
     * Save the student's edit of their booking (note and files) under the booking lock, after reading the booking
     * again with {@see require_booking_editable()}.
     *
     * The teacher's marking of attendance does not take this lock: when it lands between this check and the save,
     * the note saved is the one the student wrote before the appointment was marked.
     *
     * @param scheduler $scheduler
     * @param int $appointmentid
     * @param int $userid the student who edits
     * @param \scheduler_booking_form $mform the edit form, which stores the data
     * @param \stdClass $formdata the submitted form data
     * @throws \moodle_exception bookinglocktimeout; anything {@see require_booking_editable()} throws
     */
    public static function update_booking(
        scheduler $scheduler,
        int $appointmentid,
        int $userid,
        \scheduler_booking_form $mform,
        \stdClass $formdata
    ): void {
        $lock = self::get_lock($scheduler);
        try {
            [, $appointment] = self::require_booking_editable($scheduler, $appointmentid, $userid);
            $mform->save_booking_data($formdata, $appointment);
        } finally {
            $lock->release();
        }
    }

    /**
     * Run a read-decide-write step while the activity's booking lock is held, releasing it in a finally block.
     *
     * The lock is not re-entrant across lock factories in one request: the callback must not call
     * {@see book()}, {@see cancel()}, {@see update_booking()} or another {@see with_lock()}. Redirects and output
     * belong after the call.
     *
     * @param scheduler $scheduler
     * @param callable $callback run with no arguments once the lock is held
     * @return mixed what the callback returns
     * @throws \moodle_exception bookinglocktimeout when the lock is not granted; the callback is not run then
     */
    public static function with_lock(scheduler $scheduler, callable $callback) {
        $lock = self::get_lock($scheduler);
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * Take the activity's booking lock; release it in a finally block.
     *
     * Every student-side booking write takes it. A teacher-side write that a student's decision reads (marking
     * attendance, removing a booking) takes it too when it must not interleave with a student's request.
     *
     * @param scheduler $scheduler
     * @return \core\lock\lock
     * @throws \moodle_exception bookinglocktimeout when another request holds it longer than {@see LOCK_TIMEOUT}
     */
    public static function get_lock(scheduler $scheduler): \core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory('mod_scheduler');
        $lock = $factory->get_lock('booking_' . $scheduler->id, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('bookinglocktimeout', 'scheduler');
        }

        return $lock;
    }

    /**
     * Tell students that the teacher cancelled their appointments, when the activity sends notifications.
     *
     * Only an appointment still ahead and not attended is worth a message, so clearing a finished term mails nobody, and
     * only a student who still takes part in the course gets one. Called after the lock is released, with a slot read
     * before the appointments went: the message names the date, the time and the place the student knew.
     *
     * @param scheduler $scheduler
     * @param slot $slot
     * @param \stdClass[] $appointments data of the appointments removed
     */
    public static function notify_students_of_removal(scheduler $scheduler, slot $slot, array $appointments): void {
        global $CFG, $DB;

        $appointments = array_filter($appointments, fn($appointment) => !$appointment->attended);
        if (!$scheduler->allownotifications || !$appointments || $slot->starttime <= time()) {
            return;
        }

        require_once($CFG->dirroot . '/mod/scheduler/mailtemplatelib.php');

        $teacher = $DB->get_record('user', ['id' => $slot->teacherid]);
        if (!$teacher) {
            return;
        }
        foreach ($appointments as $appointment) {
            $student = $DB->get_record('user', ['id' => $appointment->studentid, 'deleted' => 0]);
            if (!$student || !is_enrolled($scheduler->get_context(), $student, '', true)) {
                continue;
            }
            \scheduler_messenger::send_slot_notification(
                $slot,
                'bookingnotification',
                'teachercancelled',
                $teacher,
                $student,
                $teacher,
                $student,
                $scheduler->get_courserec()
            );
        }
    }

    /**
     * Tell the slot's teacher about each booked or cancelled appointment, when the activity sends notifications.
     *
     * @param scheduler $scheduler
     * @param slot $slot
     * @param array $appointments appointment models or records, each with a studentid
     * @param string $template 'applied' or 'cancelled'
     */
    private static function notify_teacher(scheduler $scheduler, slot $slot, array $appointments, string $template): void {
        global $CFG, $DB;

        if (!$scheduler->allownotifications) {
            return;
        }

        require_once($CFG->dirroot . '/mod/scheduler/mailtemplatelib.php');

        $teacher = $DB->get_record('user', ['id' => $slot->teacherid], '*', MUST_EXIST);
        $course = $scheduler->get_courserec();
        foreach ($appointments as $appointment) {
            $student = $DB->get_record('user', ['id' => $appointment->studentid], '*', MUST_EXIST);
            \scheduler_messenger::send_slot_notification(
                $slot,
                'bookingnotification',
                $template,
                $student,
                $teacher,
                $teacher,
                $student,
                $course
            );
        }
    }
}
