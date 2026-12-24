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
 * Prints the screen that displays a single student to a teacher.
 *
 * Included by view.php (what=viewstudent) on the teacher side, in that file's scope.
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/scheduler/locallib.php');

$appointmentid = required_param('appointmentid', PARAM_INT);
[$slot, $appointment] = $scheduler->get_slot_appointment($appointmentid);
$studentid = $appointment->studentid;

$permissions->ensure($permissions->can_see_appointment($appointment));

$urlparas = ['what' => 'viewstudent',
    'id' => $scheduler->cmid,
    'appointmentid' => $appointmentid,
    'course' => $scheduler->courseid, ];
$taburl = new moodle_url('/mod/scheduler/view.php', $urlparas);
$PAGE->set_url($taburl);

// Other appointments of the student: only those the viewer may see.
$rules = new \mod_scheduler\local\teacher\rules($scheduler, $permissions, (int) $USER->id);
$appts = $rules->visible_student_appointments($scheduler->get_appointments_for_student($studentid));

$pages = ['thisappointment'];
if ($slot->get_appointment_count() > 1 && $rules->can_see_other_students($appointment)) {
    $pages[] = 'otherstudents';
}

if (count($appts) > 1) {
    $pages[] = 'otherappointments';
}

if (!in_array($subpage, $pages)) {
    $subpage = 'thisappointment';
}

// Process edit form before page output starts.
if ($subpage == 'thisappointment') {
    require_once($CFG->dirroot . '/mod/scheduler/appointmentforms.php');

    $actionurl = new moodle_url($taburl, ['page' => 'thisappointment']);
    $returnurl = new moodle_url($taburl, ['page' => 'thisappointment']);

    $distribute = ($slot->get_appointment_count() > 1);
    $gradeedit = $permissions->can_edit_grade($appointment);
    $mform = new scheduler_editappointment_form($appointment, $actionurl, $permissions, $distribute);
    $mform->set_data($mform->prepare_appointment_data($appointment));

    if ($mform->is_cancelled()) {
        redirect($returnurl);
    } else if ($formdata = $mform->get_data()) {
        $mform->save_appointment_data($formdata, $appointment);
        redirect($returnurl);
    }
}

echo $output->header();

// Print user summary.

scheduler_print_user($DB->get_record('user', ['id' => $appointment->studentid]), $course);

// Print tabs.
$tabrows = [];
$row  = [];

if (count($pages) > 1) {
    foreach ($pages as $tabpage) {
        $tabname = get_string('tab-' . $tabpage, 'scheduler');
        $row[] = new tabobject($tabpage, new moodle_url($taburl, ['subpage' => $tabpage]), $tabname);
    }

    $tabrows[] = $row;
    print_tabs($tabrows, $subpage);
}

$totalgradeinfo = new scheduler_totalgrade_info($scheduler, $scheduler->get_gradebook_info($appointment->studentid));
// A student who reached this screen for their own appointment is not shown a grade the gradebook hides from them.
$showgrades = $scheduler->can_view_grade_of((int) $appointment->studentid, (int) $USER->id);

if ($subpage == 'thisappointment') {
    $ai = scheduler_appointment_info::make_for_teacher($slot, $appointment);
    echo $output->render($ai);

    $mform->display();

    if ($showgrades) {
        echo $output->render($totalgradeinfo);
    }
} else if ($subpage == 'otherappointments') {
    // Print table of other appointments of the same student.

    $studenturl = new moodle_url($taburl, ['page' => 'thisappointment']);
    $table = new scheduler_slot_table($scheduler, $showgrades, $studenturl);
    $table->showattended = true;
    $table->showteachernotes = true;
    $table->showeditlink = true;
    $table->showlocation = false;

    foreach ($appts as $appt) {
        $table->add_slot($appt->get_slot(), $appt, null, false, false, false, $rules->can_see_teacher_note($appt));
    }

    echo $output->render($table);

    if ($showgrades) {
        $totalgradeinfo->showtotalgrade = true;
        $totalgradeinfo->totalgrade = $scheduler->get_user_grade($appointment->studentid);
        echo $output->render($totalgradeinfo);
    }
} else if ($subpage == 'otherstudents') {
    // Print table of other students in the same slot.

    $ai = scheduler_appointment_info::make_from_slot($slot, false);
    echo $output->render($ai);

    if ($rules->can_see_teacher_note($appointment)) {
        $studenturl = new moodle_url($taburl, ['page' => 'thisappointment']);
        $table = new scheduler_slot_table($scheduler, true, $studenturl);
        $table->showattended = true;
        $table->showslot = false;
        $table->showstudent = true;
        $table->showteachernotes = true;
        $table->showeditlink = true;

        foreach ($rules->visible_slot_appointments($slot) as $otherappointment) {
            $showgrade = $rules->can_view_grade($otherappointment);
            $table->add_slot($otherappointment->get_slot(), $otherappointment, null, false, false, false, true, $showgrade);
        }

        echo $output->render($table);
    } else {
        // A viewer who reached the tab as the appointment's student sees what the student screen shows: names, and
        // the grades of others only with seeotherstudentsresults.
        $showothergrades = \mod_scheduler\permission\permissions_manager::holds(
            'mod/scheduler:seeotherstudentsresults',
            $context,
            (int) $USER->id
        );
        $others = new scheduler_student_list($scheduler, $scheduler->uses_grades());
        foreach ($rules->co_booked_appointments($slot) as $otherappointment) {
            $own = (int) $otherappointment->studentid === (int) $USER->id;
            if ($own) {
                $showgrade = $showgrades;
            } else {
                $showgrade = $showothergrades
                    && !($scheduler->get_gradebook_info($otherappointment->studentid)?->hidden ?? false);
            }
            $others->add_student($otherappointment, $own, false, $showgrade);
        }
        echo $output->render($others);
    }
}

echo $output->continue_button(new moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]));
echo $output->footer($course);
exit;
