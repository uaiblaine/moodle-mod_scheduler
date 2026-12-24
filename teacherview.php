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
 * Contains various sub-screens that a teacher can see.
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_scheduler\permission\permissions_manager;
use mod_scheduler\local\teacher\rules;
use mod_scheduler\model\scheduler;

/**
 * Print a menu of the existing slots a student or a group can be booked into.
 *
 * Only slots the teacher may edit are offered, since choosing one opens its edit form.
 *
 * @param scheduler $scheduler
 * @param rules $rules the teacher's rules in this scheduler
 * @param int $studentid student to schedule; 0 when scheduling a group
 * @param int $groupid group to schedule; 0 when scheduling a single student
 */
function scheduler_print_schedulebox(scheduler $scheduler, rules $rules, $studentid, $groupid = 0) {
    global $output;

    $availableslots = array_filter(
        $scheduler->get_slots_available_to_student($studentid),
        fn($slot) => $rules->can_edit_slot($slot)
    );

    $startdatemem = '';
    $starttimemem = '';
    $availableslotsmenu = [];
    foreach ($availableslots as $slot) {
        $startdatecnv = $output->userdate($slot->starttime);
        $starttimecnv = $output->usertime($slot->starttime);

        $startdatestr = ($startdatemem != '' && $startdatemem == $startdatecnv) ? "-----------------" : $startdatecnv;
        $starttimestr = ($starttimemem != '' && $starttimemem == $starttimecnv) ? '' : $starttimecnv;

        $startdatemem = $startdatecnv;
        $starttimemem = $starttimecnv;

        $url = new moodle_url(
            '/mod/scheduler/view.php',
            ['id' => $scheduler->cmid, 'slotid' => $slot->id]
        );
        if ($groupid) {
            $url->param('what', 'schedulegroup');
            $url->param('subaction', 'dochooseslot');
            $url->param('groupid', $groupid);
        } else {
            $url->param('what', 'schedule');
            $url->param('subaction', 'dochooseslot');
            $url->param('studentid', $studentid);
        }

        $availableslotsmenu[$url->out()] = "$startdatestr $starttimestr";
    }

    $chooser = new url_select($availableslotsmenu);

    if ($availableslots) {
        echo $output->box_start();
        echo $output->heading(get_string('chooseexisting', 'scheduler'), 3);
        echo $output->render($chooser);
        echo $output->box_end();
    }
}

$rules = new rules($scheduler, $permissions, (int) $USER->id);
$subpage = $rules->resolve_subpage($subpage);

// Load group restrictions.
$groupmode = groups_get_activity_groupmode($cm);
$currentgroup = false;
if ($groupmode) {
    $currentgroup = groups_get_activity_group($cm, true);
}

// All group arrays in the following are in the format used by groups_get_all_groups.
// The special value '' (empty string) is used to signal "all groups" (no restrictions).

// Find groups which the current teacher can see ($groupsicansee, $groupsicurrentlysee).
// $groupsicansee contains all groups that a teacher potentially has access to.
// $groupsicurrentlysee may be restricted by the user to one group, using the drop-down box.
$userfilter = $USER->id;
if (permissions_manager::holds('moodle/site:accessallgroups', $context, (int) $USER->id)) {
    $userfilter = 0;
}

$groupsicansee = '';
$groupsicurrentlysee = '';
if ($groupmode) {
    if ($userfilter) {
        $groupsicansee = groups_get_all_groups($COURSE->id, $userfilter, $cm->groupingid);
    }

    $groupsicurrentlysee = $groupsicansee;
    if ($currentgroup) {
        if ($userfilter && !groups_is_member($currentgroup, $userfilter)) {
            $groupsicurrentlysee = [];
        } else {
            $cgobj = groups_get_group($currentgroup);
            $groupsicurrentlysee = [$currentgroup => $cgobj];
        }
    }
}

// Find groups which the current teacher can schedule as a group ($groupsicanschedule).
$groupsicanschedule = $rules->get_schedulable_groups();

// Find groups which can book an appointment with the current teacher ($groupsthatcanseeme).

$groupsthatcanseeme = '';
if ($groupmode) {
    $groupsthatcanseeme = groups_get_all_groups($COURSE->id, $USER->id, $cm->groupingid);
}


$taburl = new moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid, 'what' => 'view', 'subpage' => $subpage]);

$baseurl = new moodle_url('/mod/scheduler/view.php', [
        'id' => $scheduler->cmid,
        'subpage' => $subpage,
        'offset' => $offset,
]);

// The URL that is used for jumping back to the view (e.g., after an action is performed).
$viewurl = new moodle_url($baseurl, ['what' => 'view']);

$PAGE->set_url($viewurl);

if ($action != 'view') {
    require_once($CFG->dirroot . '/mod/scheduler/slotforms.php');
    require_once($CFG->dirroot . '/mod/scheduler/teacherview.controller.php');

    // The screens below act on what this check returns; it refuses before any output.
    $screen = scheduler_teacher_require_screen($action, $subaction, $scheduler, $permissions, $rules);
}

/************************************ View : New single slot form ****************************************/
if ($action == 'addslot') {
    $actionurl = new moodle_url($baseurl, ['what' => 'addslot']);

    if (!$scheduler->has_available_teachers()) {
        throw new moodle_exception('needteachers', 'scheduler', $viewurl);
    }

    $mform = new scheduler_editslot_form($actionurl, $scheduler, $cm, $groupsicansee);

    if ($mform->is_cancelled()) {
        redirect($viewurl);
    } else if (($formdata = $mform->get_data()) && ($slot = scheduler_teacher_save_slot($mform, 0, $formdata))) {
        \mod_scheduler\event\slot_added::create_from_slot($slot)->trigger();
        redirect(
            $viewurl,
            get_string('oneslotadded', 'scheduler'),
            0,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else {
        echo $output->header();
        echo $output->heading(get_string('addsingleslot', 'scheduler'));
        $mform->display();
        echo $output->footer($course);
        die;
    }
}

/************************************ View : Update single slot form ****************************************/
if ($action == 'updateslot') {
    $slot = $screen->slot;
    $slotid = (int) $slot->id;

    if ($slot->starttime % 300 !== 0 || $slot->duration % 5 !== 0) {
        $timeoptions = ['step' => 1, 'optional' => false];
    } else {
        $timeoptions = ['step' => 5, 'optional' => false];
    }

    $actionurl = new moodle_url($baseurl, ['what' => 'updateslot', 'slotid' => $slotid]);

    $mform = new scheduler_editslot_form($actionurl, $scheduler, $cm, $groupsicansee, [
            'slotid' => $slotid,
            'timeoptions' => $timeoptions, ]);
    $data = $mform->prepare_formdata($slot);
    $mform->set_data($data);

    if ($mform->is_cancelled()) {
        redirect($viewurl);
    } else if (($formdata = $mform->get_data()) && scheduler_teacher_save_slot($mform, $slotid, $formdata)) {
        redirect(
            $viewurl,
            get_string('slotupdated', 'scheduler'),
            0,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else {
        echo $output->header();
        echo $output->heading(get_string('updatesingleslot', 'scheduler'));
        $mform->display();
        echo $output->footer($course);
        die;
    }
}

/************************************ Add session multiple slots form ****************************************/
if ($action == 'addsession') {
    $actionurl = new moodle_url($baseurl, ['what' => 'addsession']);

    if (!$scheduler->has_available_teachers()) {
        throw new moodle_exception('needteachers', 'scheduler', $viewurl);
    }

    $mform = new scheduler_addsession_form($actionurl, $scheduler, $cm, $groupsicansee);

    if ($mform->is_cancelled()) {
        redirect($viewurl);
    } else if ($formdata = $mform->get_data()) {
        scheduler_action_doaddsession($scheduler, $formdata, $viewurl);
    } else {
        echo $output->header();
        echo $output->heading(get_string('addsession', 'scheduler'));
        $mform->display();
        echo $output->footer();
        die;
    }
}

/************************************ Schedule a student form ***********************************************/
if ($action == 'schedule') {
    $student = $screen->student;
    $studentid = (int) $student->id;

    echo $output->header();

    if ($subaction == 'dochooseslot') {
        $slot = $screen->slot;
        $slotid = (int) $slot->id;

        $actionurl = new moodle_url($baseurl, ['what' => 'updateslot', 'slotid' => $slotid]);

        $repeats = $slot->get_appointment_count() + 1;
        $mform = new scheduler_editslot_form(
            $actionurl,
            $scheduler,
            $cm,
            $groupsicansee,
            ['slotid' => $slotid, 'repeats' => $repeats]
        );
        $data = $mform->prepare_formdata($slot);
        $data->studentid[] = $studentid;
        $mform->set_data($data);

        echo $output->heading(get_string('updatesingleslot', 'scheduler'), 2);
        $mform->display();
    } else if (empty($subaction)) {
        $actionurl = new moodle_url($baseurl, ['what' => 'addslot']);

        $mform = new scheduler_editslot_form($actionurl, $scheduler, $cm, $groupsicansee);

        $data = [];
        $data['studentid'][0] = $studentid;
        $mform->set_data($data);

        echo $output->heading(get_string('scheduleappointment', 'scheduler', fullname($student)));

        scheduler_print_schedulebox($scheduler, $rules, $studentid);

        echo $output->box_start();
        echo $output->heading(get_string('scheduleinnew', 'scheduler'), 3);
        $mform->display();
        echo $output->box_end();
    }

    echo $output->footer();
    die();
}

/************************************ Schedule a whole group in form ***********************************************/
if ($action == 'schedulegroup') {
    $group = $screen->group;
    $groupid = (int) $group->id;
    $members = $screen->members;

    echo $output->header();

    if ($subaction == 'dochooseslot') {
        $slot = $screen->slot;
        $slotid = (int) $slot->id;

        $actionurl = new moodle_url($baseurl, ['what' => 'updateslot', 'slotid' => $slotid]);

        $repeats = $slot->get_appointment_count() + count($members);
        $mform = new scheduler_editslot_form(
            $actionurl,
            $scheduler,
            $cm,
            $groupsicansee,
            ['slotid' => $slotid, 'repeats' => $repeats]
        );
        $data = $mform->prepare_formdata($slot);
        $data->bookinggroupid = $groupid;
        foreach ($members as $member) {
            $data->studentid[] = $member->id;
        }

        $mform->set_data($data);

        echo $output->heading(get_string('updatesingleslot', 'scheduler'), 3);
        $mform->display();
    } else if (empty($subaction)) {
        $actionurl = new moodle_url($baseurl, ['what' => 'addslot']);

        $data = [
            'bookinggroupid' => $groupid,
        ];
        $i = 0;
        foreach ($members as $member) {
            $data['studentid'][$i] = $member->id;
            $i++;
        }

        $data['exclusivity'] = $i;

        $mform = new scheduler_editslot_form($actionurl, $scheduler, $cm, $groupsicansee, ['repeats' => $i]);
        $mform->set_data($data);

        echo $output->heading(get_string('scheduleappointment', 'scheduler', format_string($group->name)));

        scheduler_print_schedulebox($scheduler, $rules, 0, $groupid);

        echo $output->box_start();
        echo $output->heading(get_string('scheduleinnew', 'scheduler'), 3);
        $mform->display();
        echo $output->box_end();
    }

    echo $output->footer();
    die();
}

/************************************ Send message to students ****************************************/
if ($action == 'sendmessage') {
    require_once($CFG->dirroot . '/mod/scheduler/message_form.php');

    $template = optional_param('template', 'none', PARAM_ALPHA);
    $recipientids = required_param('recipients', PARAM_SEQUENCE);

    $actionurl = new moodle_url(
        '/mod/scheduler/view.php',
        ['what' => 'sendmessage', 'id' => $cm->id, 'subpage' => $subpage,
        'template' => $template,
        'recipients' => $recipientids,
        ]
    );

    $templatedata = [];
    if ($template != 'none') {
        $vars = scheduler_messenger::get_scheduler_variables($scheduler, null, $USER, null, $COURSE, null);
        $templatedata['subject'] = scheduler_messenger::compile_mail_template($template, 'subject', $vars);
        $templatedata['body'] = scheduler_messenger::compile_mail_template($template, 'html', $vars);
    }

    $templatedata['recipients'] = $screen->recipients;
    $templatedata['showemails'] = $rules->can_show_recipient_emails();

    $mform = new scheduler_message_form($actionurl, $scheduler, $templatedata);

    if ($mform->is_cancelled()) {
        redirect($viewurl);
    } else if ($formdata = $mform->get_data()) {
        scheduler_action_dosendmessage($scheduler, $formdata, $viewurl);
    } else {
        echo $output->header();
        echo $output->heading(get_string('sendmessage', 'scheduler'));
        $mform->display();
        echo $output->footer();
        die;
    }
}


/****************** Standard view ***********************************************/


// Trigger view event.
\mod_scheduler\event\appointment_list_viewed::create_from_scheduler($scheduler)->trigger();


// Print top tabs.

// Links that perform an action carry the session key; navigation (paging, screens that only show a form) is built
// from the clean view URL, so a copied or shared address never holds the key.
$actionurl = new moodle_url($viewurl, ['sesskey' => sesskey()]);

$inactive = [];
if (
    $DB->count_records('scheduler_slots', ['schedulerid' => $scheduler->id]) <=
         $DB->count_records('scheduler_slots', ['schedulerid' => $scheduler->id, 'teacherid' => $USER->id])
) {
    // Every slot belongs to the current teacher, so "All appointments" would show nothing more.
    $inactive[] = 'allappointments';
    if ($subpage == 'allappointments') {
        $subpage = 'myappointments';
    }
}

echo $output->header();

echo $output->teacherview_tabs($scheduler, $permissions, $taburl, $subpage, $inactive);
if ($groupmode) {
    if ($subpage == 'allappointments') {
        groups_print_activity_menu($cm, $taburl);
    } else {
        $a = new stdClass();
        $a->groupmode = get_string($groupmode == VISIBLEGROUPS ? 'groupsvisible' : 'groupsseparate');
        $groupnames = [];
        foreach ($groupsthatcanseeme as $id => $group) {
            $groupnames[] = format_string($group->name, true, ['context' => $context]);
        }

        $a->grouplist = implode(', ', $groupnames);
        $messagekey = $groupsthatcanseeme ? 'groupmodeyourgroups' : 'groupmodeyourgroupsempty';
        $message = get_string($messagekey, 'scheduler', $a);
        echo html_writer::div($message, 'groupmodeyourgroups');
    }
}


if ($subpage == 'allappointments') {
    $teacherid = 0;
    $slotgroup = $currentgroup;
} else {
    $teacherid = $USER->id;
    $slotgroup = 0;
    $subpage = 'myappointments';
}

// A user bounded to their own groups who is in none sees no other teacher's slot (core reports their group as 0).
$noslots = $subpage == 'allappointments' && $rules->get_visible_group_ids((int) $currentgroup) === [];
$sqlcount = $noslots ? 0 : $scheduler->count_slots_for_teacher($teacherid, $slotgroup);

$pagesize = 25;
if ($offset == -1) {
    if ($sqlcount > $pagesize) {
        $offsetcount = $scheduler->count_slots_for_teacher($teacherid, $slotgroup, true);
        $offset = floor($offsetcount / $pagesize);
    } else {
        $offset = 0;
    }
}

if ($offset * $pagesize >= $sqlcount && $sqlcount > 0) {
    $offset = floor(($sqlcount - 1) / $pagesize);
}

$slots = $noslots ? [] : $scheduler->get_slots_for_teacher($teacherid, $slotgroup, $offset * $pagesize, $pagesize);

echo $output->heading(get_string('slots', 'scheduler'));

// Print instructions and button for creating slots.
$key = ($slots) ? 'addslot' : 'welcomenewteacher';
echo html_writer::div(get_string($key, 'scheduler'));


$commandbar = new scheduler_command_bar();
$commandbar->title = get_string('actions', 'scheduler');

$addbuttons = [];
$addbuttons[] = $commandbar->action_menu_link(new moodle_url($viewurl, ['what' => 'addsession']), 'addsession', 't/add');
$addbuttons[] = $commandbar->action_menu_link(new moodle_url($viewurl, ['what' => 'addslot']), 'addsingleslot', 't/add');
$commandbar->add_group(get_string('addcommands', 'scheduler'), $addbuttons);

// If slots already exist, also show delete buttons.
if ($slots) {
    $delbuttons = [];

    // The delete commands open the server's confirmation page, which posts the session key: navigation links.
    $delselectedurl = new moodle_url($viewurl, ['what' => 'deleteslots']);
    $PAGE->requires->js_call_amd('mod_scheduler/delselected', 'init', [$delselectedurl->out(false)]);
    $delselected = $commandbar->action_menu_link(
        $delselectedurl,
        'deleteselection',
        't/delete',
        null,
        'delselected'
    );
    $delbuttons[] = $delselected;

    if ($permissions->can_edit_all_slots() && $subpage == 'allappointments') {
        $delbuttons[] = $commandbar->action_menu_link(
            new moodle_url($viewurl, ['what' => 'deleteall']),
            'deleteallslots',
            't/delete'
        );
        $delbuttons[] = $commandbar->action_menu_link(
            new moodle_url($viewurl, ['what' => 'deleteallunused']),
            'deleteallunusedslots',
            't/delete'
        );
    }

    $delbuttons[] = $commandbar->action_menu_link(
        new moodle_url($viewurl, ['what' => 'deleteunused']),
        'deleteunusedslots',
        't/delete'
    );
    $delbuttons[] = $commandbar->action_menu_link(
        new moodle_url($viewurl, ['what' => 'deleteonlymine']),
        'deletemyslots',
        't/delete'
    );

    $commandbar->add_group(get_string('deletecommands', 'scheduler'), $delbuttons);
}

echo $output->render($commandbar);


// Some slots already exist - prepare the table of slots.
if ($slots) {
    $slotman = new scheduler_slot_manager($scheduler, $actionurl);
    $slotman->showteacher = ($subpage == 'allappointments');

    foreach ($slots as $slot) {
        $editable = $permissions->can_edit_slot($slot);

        $studlist = new scheduler_student_list($slotman->scheduler);
        $studlist->expandable = false;
        $studlist->expanded = true;
        $studlist->editable = $editable;
        $studlist->linkappointment = true;
        $studlist->checkboxname = 'seen[]';
        $studlist->buttontext = get_string('saveseen', 'scheduler');
        $studlist->actionurl = new moodle_url($viewurl, ['what' => 'saveseen', 'slotid' => $slot->id]);
        // A slot in the viewer's scope may hold bookings of students of its teacher's other groups.
        foreach ($rules->visible_slot_appointments($slot) as $app) {
            $studlist->add_student(
                $app,
                false,
                $app->is_attended(),
                $rules->can_view_grade($app),
                $scheduler->uses_studentdata(),
                $permissions->can_edit_attended($app)
            );
        }

        $slotman->add_slot($slot, $studlist, $editable);
    }

    echo $output->render($slotman);

    if ($sqlcount > $pagesize) {
        echo $output->paging_bar($sqlcount, $offset, $pagesize, $viewurl, 'offset');
    }

    // Instruction for teacher to click Seen box after appointment.
    echo html_writer::div(get_string('markseen', 'scheduler'));
}

$groupfilter = ($subpage == 'myappointments') ? $groupsthatcanseeme : $groupsicurrentlysee;
$maxlistsize = get_config('mod_scheduler', 'maxstudentlistsize');
$students = [];
$reminderstudents = [];
if ($groupfilter === '') {
    $students = $scheduler->get_students_for_scheduling('', $maxlistsize);
    if ($scheduler->allows_unlimited_bookings()) {
        $reminderstudents  = $scheduler->get_students_for_scheduling('', $maxlistsize, true);
    } else {
        $reminderstudents = $students;
    }
} else if (count($groupfilter) > 0) {
    $students = $scheduler->get_students_for_scheduling(array_keys($groupfilter), $maxlistsize);
    if ($scheduler->allows_unlimited_bookings()) {
        $reminderstudents = $scheduler->get_students_for_scheduling(array_keys($groupfilter), $maxlistsize, true);
    } else {
        $reminderstudents = $students;
    }
}

if ($students === 0) {
    $nostudentstr = get_string('noexistingstudents', 'scheduler');
    if ($COURSE->id == SITEID) {
        $nostudentstr .= '<br/>' . get_string('howtoaddstudents', 'scheduler');
    }

    echo $output->notification($nostudentstr, 'notifyproblem');
} else if (is_integer($students)) {
    // There are too many students who still have to make appointments, don't display a list.
    $toomanystr = get_string('missingstudentsmany', 'scheduler', $students);
    echo $output->notification($toomanystr, 'notifymessage');
} else if (count($students) > 0) {
    if (count($reminderstudents) > 0) {
        $studids = implode(',', array_keys($reminderstudents));

        $messageurl = new moodle_url($viewurl, ['what' => 'sendmessage', 'recipients' => $studids]);
        $invitationurl = new moodle_url($messageurl, ['template' => 'invite']);
        $reminderurl = new moodle_url($messageurl, ['template' => 'invitereminder']);

        $maildisplay = '';
        $maildisplay .= html_writer::link($invitationurl, get_string('sendinvitation', 'scheduler'));
        $maildisplay .= ' &mdash; ';
        $maildisplay .= html_writer::link($reminderurl, get_string('sendreminder', 'scheduler'));

        echo $output->box_start('maildisplay my-3');
        // Print number of students who still have to make an appointment.
        echo $output->heading(get_string('missingstudents', 'scheduler', count($reminderstudents)), 3);
        // Links to the invitation and reminder message forms.
        echo $maildisplay;
        echo $output->box_end();
    }

    $userfields = scheduler_get_user_fields(null, $context);
    $fieldtitles = [];
    foreach ($userfields as $f) {
        $fieldtitles[] = $f->title;
    }

    $studtable = new scheduler_scheduling_list($scheduler, $fieldtitles);
    $studtable->id = 'studentstoschedule';

    foreach ($students as $student) {
        $picture = $output->user_picture($student);
        $name = $output->user_profile_link($scheduler, $student);
        $actions = [];
        $actions[] = new action_menu_link_secondary(
            new moodle_url($viewurl, ['what' => 'schedule', 'studentid' => $student->id]),
            new pix_icon('e/insert_date', '', 'moodle'),
            get_string('scheduleinslot', 'scheduler')
        );
        $actions[] = new action_menu_link_secondary(
            new moodle_url($actionurl, ['what' => 'markasseennow', 'studentid' => $student->id]),
            new pix_icon('t/approve', '', 'moodle'),
            get_string('markasseennow', 'scheduler')
        );

        $userfields = scheduler_get_user_fields($student, $context);
        $fieldvals = [];
        foreach ($userfields as $f) {
            $fieldvals[] = $f->value;
        }

        $studtable->add_line($picture, $name, $fieldvals, $actions);
    }

    $divclass = 'schedulelist ' . ($scheduler->is_group_scheduling_enabled() ? 'halfsize' : 'fullsize');
    echo html_writer::start_div($divclass);
    echo $output->heading(get_string('schedulestudents', 'scheduler'), 3);

    // Print table of students who still have to make appointments.
    echo $output->render($studtable);
    echo html_writer::end_div();

    if ($scheduler->is_group_scheduling_enabled()) {
        // Print list of groups that can be scheduled.

        echo html_writer::start_div('schedulelist halfsize');
        echo $output->heading(get_string('schedulegroups', 'scheduler'), 3);

        if (empty($groupsicanschedule)) {
            echo $output->notification(get_string('nogroups', 'scheduler'));
        } else {
            $grouptable = new scheduler_scheduling_list($scheduler, []);
            $grouptable->id = 'groupstoschedule';

            $groupcnt = 0;
            foreach ($groupsicanschedule as $group) {
                $members = groups_get_members($group->id, 'u.*', 'u.lastname, u.firstname');
                if (empty($members)) {
                    continue;
                }

                if (!$scheduler->has_slots_booked_for_group($group->id, false, $scheduler->schedulermode == 'onetime')) {
                    $picture = print_group_picture($group, $course->id, false, true, true);
                    $name = format_string($group->name, true, ['context' => $context]);
                    $groupmembers = [];
                    foreach ($members as $member) {
                        $groupmembers[] = fullname($member);
                    }

                    $name .= ' [' . implode(', ', $groupmembers) . ']';
                    $actions = [];
                    $actions[] = new action_menu_link_secondary(
                        new moodle_url($viewurl, ['what' => 'schedulegroup', 'groupid' => $group->id]),
                        new pix_icon('e/insert_date', '', 'moodle'),
                        get_string('scheduleinslot', 'scheduler')
                    );

                    $grouptable->add_line($picture, $name, [], $actions);
                    $groupcnt++;
                }
            }

            // Print table of groups that still need to make appointments.
            if ($groupcnt > 0) {
                echo $output->render($grouptable);
            } else {
                echo $output->notification(get_string('nogroups', 'scheduler'));
            }
        }

        echo html_writer::end_div();
    }
} else {
    echo $output->notification(get_string('noexistingstudents', 'scheduler'));
}

echo $output->footer();
