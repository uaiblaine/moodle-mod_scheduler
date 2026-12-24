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
 * Student scheduler screen (where students choose appointments).
 *
 * @package    mod_scheduler
 * @copyright  2011 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_scheduler\permission\permissions_manager;

$appointgroup = optional_param('appointgroup', -1, PARAM_INT);

\mod_scheduler\event\booking_form_viewed::create_from_scheduler($scheduler)->trigger();

$PAGE->set_docs_path('mod/scheduler/studentview');

$urlparas = ['id' => $scheduler->cmid];
if ($appointgroup >= 0) {
    $urlparas['appointgroup'] = $appointgroup;
}

// Navigation (the group menu, paging) uses the clean URL; only the links that perform an action carry the key.
$viewurl = new moodle_url('/mod/scheduler/view.php', $urlparas);
$actionurl = new moodle_url($viewurl, ['sesskey' => sesskey()]);


// General permissions check.
permissions_manager::require_holds('mod/scheduler:viewslots', $context, (int) $USER->id);
$bookingisopen = $scheduler->is_booking_open();
$canbook = permissions_manager::holds('mod/scheduler:appoint', $context, (int) $USER->id) && $bookingisopen;
$canseefull = permissions_manager::holds('mod/scheduler:viewfullslots', $context, (int) $USER->id);

if ($scheduler->is_group_scheduling_enabled()) {
    $mygroupsforscheduling = groups_get_all_groups($scheduler->courseid, $USER->id, $scheduler->bookingrouping, 'g.id, g.name');
    if ($appointgroup > 0 && !array_key_exists($appointgroup, $mygroupsforscheduling)) {
        throw new moodle_exception('nopermissions');
    }
}

if ($scheduler->is_group_scheduling_enabled()) {
    $canbook = $canbook && ($appointgroup >= 0);
} else {
    $appointgroup = 0;
}


require_once($CFG->dirroot . '/mod/scheduler/studentview.controller.php');

echo $output->header();


// The student's own grades, unless the gradebook hides them from the student.
$showowngrades = $scheduler->can_view_grade_of((int) $USER->id, (int) $USER->id);
// Print total grade (if any).
if ($showowngrades) {
    $totalgrade = $scheduler->get_user_grade($USER->id);
    $gradebookinfo = $scheduler->get_gradebook_info($USER->id);

    if ($gradebookinfo && ($totalgrade || $gradebookinfo->overridden)) {
        $grademsg = '';
        if ($gradebookinfo->overridden) {
            $grademsg = html_writer::tag(
                'p',
                get_string('overriddennotice', 'grades'),
                ['class' => 'overriddennotice']
            );
        }

        $grademsg .= get_string('yourtotalgrade', 'scheduler', $gradebookinfo->str_grade);
        echo html_writer::div($grademsg, 'totalgrade');
    }
}

// Print group selection menu if given; it serves booking and cancelling, so only while booking is open.
if ($bookingisopen && $scheduler->is_group_scheduling_enabled()) {
    $groupchoice = [];
    if ($scheduler->is_individual_scheduling_enabled()) {
        $groupchoice[0] = get_string('myself', 'scheduler');
    }

    foreach ($mygroupsforscheduling as $group) {
        $groupchoice[$group->id] = format_string($group->name, true, ['context' => $context]);
    }

    $select = $output->single_select(
        $viewurl,
        'appointgroup',
        $groupchoice,
        $appointgroup,
        [-1 => 'choosedots'],
        'appointgroupform'
    );
    echo html_writer::div(get_string('appointforgroup', 'scheduler', $select), 'dropdownmenu');
}

if (!$scheduler->has_booking_started()) {
    $message = get_string('bookingnotstarted', 'scheduler', userdate($scheduler->bookingstart));
    echo $output->notification($message, \core\output\notification::NOTIFY_INFO);
}

if ($scheduler->has_booking_ended()) {
    $message = get_string('bookingended', 'scheduler', userdate($scheduler->bookingend));
    echo $output->notification($message, \core\output\notification::NOTIFY_INFO);
}

// The co-booked students of a slot are listed only within the student's groups.
$corules = \mod_scheduler\local\teacher\rules::for_current_user($scheduler);

// Get past (attended) slots.

$pastslots = $scheduler->get_attended_slots_for_student($USER->id);

if (count($pastslots) > 0) {
    $slottable = new scheduler_slot_table($scheduler, $showowngrades);
    foreach ($pastslots as $pastslot) {
        $appointment = $pastslot->get_student_appointment($USER->id);

        $showothermembers = $pastslot->visibility == SCHEDULER_VISIBILITY_ALL ||
                ($pastslot->visibility == SCHEDULER_VISIBILITY_SLOT && $appointment !== null);

        if (
            $pastslot->is_groupslot() && $showothermembers
            && permissions_manager::holds('mod/scheduler:seeotherstudentsresults', $context, (int) $USER->id)
        ) {
            $others = new scheduler_student_list($scheduler, true);
            foreach ($corules->co_booked_appointments($pastslot) as $otherapp) {
                $othermark = $scheduler->get_gradebook_info($otherapp->studentid);
                $gradehidden = !is_null($othermark) && ($othermark->hidden <> 0);
                $others->add_student($otherapp, $otherapp->studentid == $USER->id, false, !$gradehidden);
            }
            $others->expandable = true;
            $others->expanded = false;
        } else {
            $others = null;
        }

        $hasdetails = $scheduler->uses_studentdata();
        $slottable->add_slot($pastslot, $appointment, $others, false, false, $hasdetails);
    }

    echo $output->heading(get_string('attendedslots', 'scheduler'), 3);
    echo $output->render($slottable);
}


$upcomingslots = $scheduler->get_upcoming_slots_for_student($USER->id);

if (count($upcomingslots) > 0) {
    $slottable = new scheduler_slot_table($scheduler, $showowngrades, $actionurl);
    foreach ($upcomingslots as $slot) {
        $appointment = $slot->get_student_appointment($USER->id);

        $showothermembers = $slot->visibility == SCHEDULER_VISIBILITY_ALL ||
                ($slot->visibility == SCHEDULER_VISIBILITY_SLOT && $appointment !== null);

        if (
            $slot->is_groupslot() && $showothermembers
            && permissions_manager::holds('mod/scheduler:seeotherstudentsbooking', $context, (int) $USER->id)
        ) {
            $showothergrades = permissions_manager::holds('mod/scheduler:seeotherstudentsresults', $context, (int) $USER->id);
            $others = new scheduler_student_list($scheduler);
            foreach ($corules->co_booked_appointments($slot) as $otherapp) {
                $gradehidden = !$scheduler->uses_grades() ||
                               (($scheduler->get_gradebook_info($otherapp->studentid)?->hidden ?? 0) <> 0) ||
                               (!$showothergrades && $otherapp->studentid <> $USER->id);
                $others->add_student($otherapp, $otherapp->studentid == $USER->id, false, !$gradehidden);
            }
            $others->expandable = true;
            $others->expanded = false;
        } else {
            $others = null;
        }

        $cancancel = $bookingisopen && $slot->is_in_bookable_period();
        $canedit = $cancancel && $scheduler->uses_studentdata();
        $canview = !$cancancel && $scheduler->uses_studentdata();
        if ($scheduler->is_group_scheduling_enabled()) {
            $cancancel = $cancancel && ($appointgroup >= 0);
        }

        // The booking is cancelled for the group or the person it was made for; otherwise the page says which.
        $cancelnote = '';
        if ($cancancel && !\mod_scheduler\local\booking::is_booked_for($scheduler, $appointment, $appointgroup)) {
            $cancancel = false;
            $bookinggroup = $mygroupsforscheduling[(int) $appointment->bookinggroupid] ?? null;
            if ($bookinggroup) {
                $groupname = format_string($bookinggroup->name, true, ['context' => $context]);
                $cancelnote = get_string('bookedforgroup', 'scheduler', $groupname);
            } else if ((int) $appointment->bookinggroupid === 0 && $scheduler->is_individual_scheduling_enabled()) {
                $cancelnote = get_string('bookedformyself', 'scheduler');
            } else {
                $cancelnote = get_string('bookedforothers', 'scheduler');
            }
        }

        $slottable->add_slot($slot, $appointment, $others, $cancancel, $canedit, $canview, true, true, $cancelnote);
    }

    echo $output->heading(get_string('upcomingslots', 'scheduler'), 3);
    echo $output->render($slottable);
}

if (!$bookingisopen) {
    // Nothing can be booked now: the student's own appointments above are the whole page.
    echo $output->footer();
    return;
}

if ($appointgroup > 0) {
    $groupalreadybooked = $scheduler->has_slots_booked_for_group(
        $appointgroup,
        false,
        $scheduler->schedulermode === 'onetime'
    );
    $bookablecnt = $groupalreadybooked ? 0 : 1;
} else {
    $bookablecnt = $scheduler->count_bookable_appointments($USER->id, false);
}

$bookableslots = array_values($scheduler->get_slots_available_to_student($USER->id, $canseefull));

if (!$canseefull && $bookablecnt == 0) {
    echo html_writer::div(get_string('canbooknofurtherappointments', 'scheduler'), 'studentbookingmessage');
} else if (count($bookableslots) == 0) {
    // No slots are available at this time.
    $noslots = get_string('noslotsavailable', 'scheduler');
    echo html_writer::div($noslots, 'studentbookingmessage');
} else {
    // The student can book (or see) further appointments, and slots are available.
    // Show the booking form.

    $booker = new scheduler_slot_booker($scheduler, $USER->id, $actionurl, $bookablecnt);

    $pagesize = 25;
    $total = count($bookableslots);
    $start = ($offset >= 0) ? $offset * $pagesize : 0;
    $end = $start + $pagesize;
    if ($end > $total) {
        $end = $total;
    }

    for ($idx = $start; $idx < $end; $idx++) {
        $slot = $bookableslots[$idx];
        $canbookthisslot = $canbook && ($bookablecnt != 0);

        $appointment = $slot->get_student_appointment($USER->id);

        $showothermembers = $slot->visibility == SCHEDULER_VISIBILITY_ALL ||
                ($slot->visibility == SCHEDULER_VISIBILITY_SLOT && $appointment !== null);

        if ($showothermembers && permissions_manager::holds('mod/scheduler:seeotherstudentsbooking', $context, (int) $USER->id)) {
            $others = new scheduler_student_list($scheduler, false);
            foreach ($corules->co_booked_appointments($slot) as $otherapp) {
                $others->add_student($otherapp, $otherapp->studentid == $USER->id);
            }

            $others->expandable = true;
            $others->expanded = false;
        } else {
            $others = null;
        }

        // Check what to print as group information...
        $remaining = $slot->count_remaining_appointments();
        if ($slot->exclusivity == 0) {
            $groupinfo = get_string('yes');
        } else if ($slot->exclusivity == 1 && $remaining == 1) {
            $groupinfo = get_string('no');
        } else {
            if ($remaining > 0) {
                $groupinfo = get_string('limited', 'scheduler', $remaining . '/' . $slot->exclusivity);
            } else {
                // The slot is full: show it as complete and offer no booking.
                $groupinfo = get_string('complete', 'scheduler');
                $canbookthisslot = false;
            }
        }

        $booker->add_slot($slot, $canbookthisslot, false, $groupinfo, $others);
    }


    $msgkey = $scheduler->has_slots_for_student($USER->id, true, false) ? 'welcomebackstudent' : 'welcomenewstudent';
    $bookingmsg1 = get_string($msgkey, 'scheduler');

    $a = $bookablecnt;
    if ($bookablecnt == 0) {
        $msgkey = 'canbooknofurtherappointments';
    } else if ($bookablecnt == 1) {
        $msgkey = ($scheduler->schedulermode == 'oneonly') ? 'canbooksingleappointment' : 'canbook1appointment';
    } else if ($bookablecnt > 1) {
        $msgkey = 'canbooknappointments';
    } else {
        // A negative count means unlimited, see scheduler::count_bookable_appointments().
        $msgkey = 'canbookunlimitedappointments';
    }

    $bookingmsg2 = get_string($msgkey, 'scheduler', $a);

    echo $output->heading(get_string('availableslots', 'scheduler'), 3);
    if ($canbook) {
        echo html_writer::div($bookingmsg1, 'studentbookingmessage');
        echo html_writer::div($bookingmsg2, 'studentbookingmessage');
    }

    if ($total > $pagesize) {
        echo $output->paging_bar($total, $offset, $pagesize, $viewurl, 'offset');
    }

    echo $output->render($booker);
    if ($total > $pagesize) {
        echo $output->paging_bar($total, $offset, $pagesize, $viewurl, 'offset');
    }
}

echo $output->footer();
