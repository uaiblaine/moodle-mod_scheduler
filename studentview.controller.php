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
 * Controller for student view
 *
 * @package    mod_scheduler
 * @copyright  2015 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_scheduler\permission\permissions_manager;

require_once($CFG->dirroot . '/mod/scheduler/mailtemplatelib.php');

/**
 * Books a slot for a student, or for the available students of a group, then redirects to $returnurl.
 *
 * The rules and the writes are {@see \mod_scheduler\local\booking::book()}. When the booking limit or the free
 * places of the slot do not allow the booking, it shows an error notification and redirects instead. Does not return.
 *
 * @param \mod_scheduler\model\scheduler $scheduler
 * @param int $slotid
 * @param int $userid
 * @param int $groupid group to book for; 0 books $userid alone; a negative value (no group chosen) is refused
 * @param scheduler_booking_form $mform booking form whose data is saved with the appointment of $userid, or null
 * @param mixed $formdata
 * @param mixed $returnurl
 * @throws moodle_exception when the slot does not exist or is not one the student could book, booking is closed,
 *         another booking holds the lock, or the requested kind of booking is not enabled
 */
function scheduler_book_slot($scheduler, $slotid, $userid, $groupid, $mform, $formdata, $returnurl) {
    $errormessage = \mod_scheduler\local\booking::book(
        $scheduler,
        (int) $slotid,
        (int) $userid,
        (int) $groupid,
        $mform,
        $formdata ?: null
    );

    if ($errormessage !== '') {
        \core\notification::error($errormessage);
    }

    redirect($returnurl);
}

/**
 * Cancels the student's own booking of a slot, or their group's, then redirects to $returnurl. Does not return.
 *
 * Says so when there was nothing to cancel: the booking was made for another group or person, or another request had
 * cancelled it already.
 *
 * @param \mod_scheduler\model\scheduler $scheduler
 * @param int $slotid
 * @param int $userid
 * @param int $groupid the group whose booking is cancelled, or 0 for the student's own
 * @param moodle_url $returnurl
 * @throws moodle_exception see {@see \mod_scheduler\local\booking::cancel()}
 */
function scheduler_cancel_booking($scheduler, int $slotid, int $userid, int $groupid, moodle_url $returnurl) {
    if (!\mod_scheduler\local\booking::cancel($scheduler, $slotid, $userid, $groupid)) {
        \core\notification::info(get_string('nothingcancelled', 'scheduler'));
    }

    redirect($returnurl);
}

$returnurlparas = ['id' => $cm->id];
if ($scheduler->is_group_scheduling_enabled()) {
    $returnurlparas['appointgroup'] = $appointgroup;
}

$returnurl = new moodle_url('/mod/scheduler/view.php', $returnurlparas);


/******************************************** Show the booking form *******************************************/

if ($action == 'bookingform') {
    require_once($CFG->dirroot . '/mod/scheduler/bookingform.php');

    require_sesskey();
    permissions_manager::require_holds('mod/scheduler:appoint', $context, (int) $USER->id);

    if (!$scheduler->is_booking_open()) {
        throw new moodle_exception('bookingnotopen', 'scheduler');
    }

    $slotid = required_param('slotid', PARAM_INT);
    $slot = $scheduler->get_slot($slotid);

    // The form shows the slot's details: only for a slot the student could book.
    \mod_scheduler\local\booking::require_slot_bookable($scheduler, $slot, $USER->id);
    if ($slot->count_remaining_appointments() == 0) {
        \core\notification::error(get_string('slot_is_just_in_use', 'scheduler'));
        redirect($returnurl);
    }

    $actionurl = new moodle_url($returnurl, ['what' => 'bookingform', 'slotid' => $slotid]);

    $mform = new scheduler_booking_form($slot, $actionurl);

    if ($mform->is_cancelled()) {
        redirect($returnurl);
    } else if (($formdata = $mform->get_data()) || $appointgroup < 0) {
        // Workaround - call scheduler_book_slot also if no group was selected, to show an error message.
        scheduler_book_slot($scheduler, $slotid, $USER->id, $appointgroup, $mform, $formdata, $returnurl);
        redirect($returnurl);
    } else {
        $groupinfo = null;
        if ($scheduler->is_group_scheduling_enabled() && $appointgroup == 0) {
            $groupinfo = get_string('myself', 'scheduler');
        } else if ($appointgroup > 0) {
            $groupinfo = $mygroupsforscheduling[$appointgroup]->name;
        }

        echo $output->header();
        echo $output->heading(get_string('bookaslot', 'scheduler'));

        $info = scheduler_appointment_info::make_from_slot($slot, true, true, $groupinfo);
        echo $output->render($info);
        $mform->display();
        echo $output->footer();
        exit();
    }
}

/************************************************ Book a slot  ************************************************/

if ($action == 'bookslot') {
    require_sesskey();
    permissions_manager::require_holds('mod/scheduler:appoint', $context, (int) $USER->id);

    // Reject this request if the user is required to go through a booking form.
    if ($scheduler->uses_bookingform()) {
        throw new moodle_exception('error');
    }

    // Get the request parameters.
    $slotid = required_param('slotid', PARAM_INT);

    scheduler_book_slot($scheduler, $slotid, $USER->id, $appointgroup, null, null, $returnurl);
}

/******************************************** Show details of booking *******************************************/

if ($action == 'viewbooking') {
    require_once($CFG->dirroot . '/mod/scheduler/bookingform.php');

    require_sesskey();
    permissions_manager::require_holds('mod/scheduler:appoint', $context, (int) $USER->id);

    $appointmentid = required_param('appointmentid', PARAM_INT);
    [$slot, $appointment] = $scheduler->get_slot_appointment($appointmentid);

    if ($appointment->studentid != $USER->id) {
        throw new moodle_exception('nopermissions');
    }

    echo $output->header();
    echo $output->heading(get_string('bookingdetails', 'scheduler'));
    $info = scheduler_appointment_info::make_from_appointment($slot, $appointment);
    echo $output->render($info);

    echo $output->continue_button($returnurl);
    echo $output->footer();
    exit();
}

/******************************************** Edit a booking *******************************************/

if ($action == 'editbooking') {
    require_once($CFG->dirroot . '/mod/scheduler/bookingform.php');

    require_sesskey();

    $appointmentid = required_param('appointmentid', PARAM_INT);
    [$slot, $appointment] = \mod_scheduler\local\booking::require_booking_editable($scheduler, $appointmentid, (int) $USER->id);

    $actionurl = new moodle_url($returnurl, ['what' => 'editbooking', 'appointmentid' => $appointmentid]);

    $mform = new scheduler_booking_form($slot, $actionurl, true);
    $mform->set_data($mform->prepare_booking_data($appointment));

    if ($mform->is_cancelled()) {
        redirect($returnurl);
    } else if ($formdata = $mform->get_data()) {
        \mod_scheduler\local\booking::update_booking($scheduler, $appointmentid, (int) $USER->id, $mform, $formdata);
        redirect($returnurl);
    } else {
        echo $output->header();
        echo $output->heading(get_string('editbooking', 'scheduler'));
        echo $output->box(format_text($scheduler->intro, $scheduler->introformat));
        $info = scheduler_appointment_info::make_from_slot($slot);
        echo $output->render($info);
        $mform->display();
        echo $output->footer();
        exit();
    }
}


/******************************** Cancel a booking (for the current student or a group) ******************************/

if ($action == 'cancelbooking') {
    require_sesskey();
    permissions_manager::require_holds('mod/scheduler:appoint', $context, (int) $USER->id);

    $slotid = required_param('slotid', PARAM_INT);
    scheduler_cancel_booking($scheduler, $slotid, (int) $USER->id, (int) $appointgroup, $returnurl);
}
