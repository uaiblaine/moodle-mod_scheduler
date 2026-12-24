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
 * Controller for all teacher-related views.
 *
 * @package    mod_scheduler
 * @copyright  2011 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_scheduler\local\booking;
use mod_scheduler\local\teacher\rules;
use mod_scheduler\local\teacher\session_size;
use mod_scheduler\model\scheduler;
use mod_scheduler\permission\scheduler_permissions;

/**
 * Add a session (confirmed action) from data entered into the add session form
 * @param \mod_scheduler\model\scheduler $scheduler
 * @param mixed $formdata
 * @param moodle_url $returnurl the URL to redirect to after the action has been performed
 */
function scheduler_action_doaddsession($scheduler, $formdata, moodle_url $returnurl) {

    global $DB, $output;

    $data = (object) $formdata;
    $rules = rules::for_current_user($scheduler);
    $rules->require_can_add_slots();
    $data->teacherid = $rules->resolve_slot_teacher($data->teacherid ?? 0);
    // The same limit as the form's: a request posted without the form is refused before the first insert.
    session_size::require_within_limit($data);
    if (!empty($data->exclusivityenable) && ($data->exclusivity ?? 0) <= 0) {
        throw new moodle_exception('exclusivitypositive', 'scheduler');
    }

    // On each selected day, create as many slots of $slot->duration minutes as fit in the time range. A conflict
    // blocks the slot unless 'forcewhenoverlap' is set and every conflict is an unbooked slot of this scheduler
    // that the user may edit, which is then deleted.
    $countslots = 0;
    $couldnotcreateslots = '';
    $slot = new stdClass();
    $slot->schedulerid = $scheduler->id;
    $slot->teacherid = $data->teacherid;
    $slot->appointmentlocation = $data->appointmentlocation;
    $slot->visibility = $data->visibility;
    $slot->meetingurl = \mod_scheduler\local\meeting_url::clean((string) ($data->meetingurl ?? ''));
    $slot->exclusivity = $data->exclusivityenable ? $data->exclusivity : 0;
    if ($data->divide) {
        $slot->duration = $data->duration;
    } else {
        $slot->duration = max(1, $data->endhour * 60 + $data->endminute - $data->starthour * 60 - $data->startminute);
    }

    $editor = $data->notes_editor;
    $context = $scheduler->get_context();
    $noteoptions = [
        'trusttext' => false,
        'maxfiles' => -1,
        'maxbytes' => 0,
        'context' => $context,
        'subdirs' => false,
    ];
    $slot->notes = '';
    $slot->notesformat = $editor['format'];
    $slot->timemodified = time();

    foreach (session_size::days((int) $data->rangestart, (int) $data->rangeend) as $eventdate) {
        $dayofweek = $eventdate['wday'];
        if (
            (($dayofweek == 1) && ($data->monday == 1)) ||
            (($dayofweek == 2) && ($data->tuesday == 1)) ||
            (($dayofweek == 3) && ($data->wednesday == 1)) ||
            (($dayofweek == 4) && ($data->thursday == 1)) ||
            (($dayofweek == 5) && ($data->friday == 1)) ||
            (($dayofweek == 6) && ($data->saturday == 1)) ||
            (($dayofweek == 0) && ($data->sunday == 1))
        ) {
            $slot->starttime = make_timestamp(
                $eventdate['year'],
                $eventdate['mon'],
                $eventdate['mday'],
                $data->starthour,
                $data->startminute
            );
            $data->timestart = $slot->starttime;
            $data->timeend = make_timestamp(
                $eventdate['year'],
                $eventdate['mon'],
                $eventdate['mday'],
                $data->endhour,
                $data->endminute
            );

            // An end time before the start time is read as the next day.
            if ($data->timestart > $data->timeend) {
                $data->timeend += DAYSECS;
            }

            if ($data->hideuntilrel == 0) {
                $slot->hideuntil = time();
            } else {
                // Whole days before, by the calendar: the hour stays the same across a change of the clocks.
                $daysbefore = intdiv((int) $data->hideuntilrel, DAYSECS);
                $slot->hideuntil = make_timestamp($eventdate['year'], $eventdate['mon'], $eventdate['mday'] - $daysbefore, 6, 0);
            }

            if ($data->emaildaterel == -1) {
                $slot->emaildate = 0;
            } else {
                $daysbefore = intdiv((int) $data->emaildaterel, DAYSECS);
                $slot->emaildate = make_timestamp($eventdate['year'], $eventdate['mon'], $eventdate['mday'] - $daysbefore, 0, 0);
            }

            while ($slot->starttime <= $data->timeend - $slot->duration * 60) {
                $conflicts = $scheduler->get_conflicts(
                    $data->timestart,
                    $data->timestart + $slot->duration * 60,
                    $data->teacherid,
                    0,
                    SCHEDULER_ALL
                );
                // The conflicting slots are reloaded and their bookings counted just before they are deleted.
                // The count and the deletion of a conflicting slot happen under the booking lock.
                $deletedslots = $conflicts ? booking::with_lock($scheduler, function () use ($rules, $conflicts, $data) {
                    $todelete = $rules->resolve_conflicts($conflicts, (bool) $data->forcewhenoverlap);
                    foreach ($todelete ?? [] as $cslot) {
                        \mod_scheduler\event\slot_deleted::create_from_slot($cslot, 'addsession-conflict')->trigger();
                        $cslot->delete();
                    }

                    return $todelete;
                }) : null;
                $resolvable = $deletedslots !== null;

                if ($conflicts) {
                    $conflictmsg = '';
                    $cl = new scheduler_conflict_list();
                    $cl->add_conflicts($rules->visible_conflicts($conflicts, (int) $data->teacherid));
                    if (!$resolvable) {
                        $conflictmsg .= get_string('conflictingslots', 'scheduler', userdate($data->timestart));
                        $conflictmsg .= $output->doc_link('mod/scheduler/conflict', '', true);
                        $conflictmsg .= $output->render($cl);
                    } else {
                        // We force: the conflicting slots were deleted above, before inserting.
                        $conflictmsg .= get_string('deletedconflictingslots', 'scheduler', userdate($data->timestart));
                        $conflictmsg .= $output->doc_link('mod/scheduler/conflict', '', true);
                        $conflictmsg .= $output->render($cl);
                    }

                    \core\notification::warning($conflictmsg);
                }

                if (!$conflicts || $resolvable) {
                    $slotid = $DB->insert_record('scheduler_slots', $slot, true, true);
                    $notes = file_save_draft_area_files(
                        $editor['itemid'],
                        $context->id,
                        'mod_scheduler',
                        'slotnote',
                        $slotid,
                        $noteoptions,
                        $editor['text']
                    );
                    $DB->set_field('scheduler_slots', 'notes', $notes, ['id' => $slotid]);
                    $slotobj = $scheduler->get_slot($slotid);
                    \mod_scheduler\event\slot_added::create_from_slot($slotobj)->trigger();
                    $countslots++;
                }

                $slot->starttime += ($slot->duration + $data->break) * 60;
                $data->timestart += ($slot->duration + $data->break) * 60;
            }
        }
    }

    $messagetype = ($countslots > 0) ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_INFO;
    $message = get_string('slotsadded', 'scheduler', $countslots);
    \core\notification::add($message, $messagetype);

    redirect($returnurl);
}

/**
 * Build the invitation message a teacher sends to one student.
 *
 * The HTML body is cleaned for every format: the readers are not trusted to receive the sender's script.
 *
 * @param \mod_scheduler\model\scheduler $scheduler
 * @param stdClass $userfrom sender
 * @param int $userto recipient id
 * @param string $subject
 * @param string $rawmessage editor text
 * @param int $format editor format
 * @return \core\message\message
 */
function scheduler_build_invitation($scheduler, $userfrom, $userto, $subject, $rawmessage, $format) {
    $message = new \core\message\message();
    $message->component = 'mod_scheduler';
    $message->name = 'invitation';
    $message->userfrom = $userfrom;
    $message->userto = $userto;
    $message->subject = $subject;
    $message->fullmessage = format_text_email($rawmessage, $format);
    $message->fullmessageformat = FORMAT_PLAIN;
    $message->fullmessagehtml = format_text($rawmessage, $format, ['context' => $scheduler->get_context()]);
    $message->courseid = $scheduler->courseid;
    $message->notification = '1';
    return $message;
}

/**
 * Send a message (confirmed action) after filling the message form
 *
 * @param \mod_scheduler\model\scheduler $scheduler
 * @param mixed $formdata
 * @param moodle_url $returnurl the URL to redirect to after the action has been performed
 */
function scheduler_action_dosendmessage($scheduler, $formdata, $returnurl) {

    global $DB, $USER;

    $data = (object) $formdata;

    // Every recipient is checked before the first message goes out.
    $recipientids = array_keys(array_filter((array) ($data->recipient ?? [])));
    $recipients = rules::for_current_user($scheduler)->require_message_recipients($recipientids);
    $recipients = array_fill_keys(array_keys($recipients), 1);
    if ($data->copytomyself) {
        $recipients[$USER->id] = 1;
    }

    $cnt = 0;
    foreach ($recipients as $recipientid => $value) {
        if ($value) {
            message_send(scheduler_build_invitation(
                $scheduler,
                $USER,
                $recipientid,
                $data->subject,
                $data->body['text'],
                $data->body['format']
            ));
            $cnt++;
        }
    }

    $message = get_string('messagesent', 'scheduler', $cnt);
    $messagetype = \core\output\notification::NOTIFY_SUCCESS;
    redirect($returnurl, $message, 0, $messagetype);
}

/**
 * Save the slot form, or keep the teacher on it when the slot changed since the form was opened.
 *
 * @param scheduler_editslot_form $mform the submitted form
 * @param int $slotid id of the slot, 0 for a new one
 * @param stdClass $formdata the submitted form data
 * @return \mod_scheduler\model\slot|null the saved slot; null when nothing was saved, with the reason in a notification:
 *         the caller shows the form again, which still holds what the teacher typed
 */
function scheduler_teacher_save_slot(
    scheduler_editslot_form $mform,
    int $slotid,
    stdClass $formdata
): ?\mod_scheduler\model\slot {
    try {
        return $mform->save_slot($slotid, $formdata);
    } catch (\mod_scheduler\local\teacher\slot_changed_exception $e) {
        \core\notification::error($e->getMessage());
        return null;
    }
}

/**
 * Delete slots (after UI button has been pushed)
 *
 * The list was read before the booking lock was taken, so each slot is read and checked again inside it: a slot already
 * gone is passed over, and one the user may no longer delete, or that is no longer unused, is kept and reported. The
 * students whose appointments went are told after the lock is released.
 *
 * @param \mod_scheduler\model\slot[] $slots list of slots to be deleted
 * @param string $action description of the action
 * @param moodle_url $returnurl the URL to redirect to after the action has been performed
 * @param bool $onlyunused delete only slots that have no booking
 */
function scheduler_action_delete_slots(array $slots, $action, moodle_url $returnurl, bool $onlyunused = false) {
    global $DB;

    $cnt = 0;
    $kept = 0;
    if ($slots) {
        $scheduler = reset($slots)->get_scheduler();
        $rules = rules::for_current_user($scheduler);
        $deleted = booking::with_lock($scheduler, function () use ($DB, $scheduler, $rules, $slots, $action, $onlyunused, &$kept) {
            $deleted = [];
            foreach ($slots as $listed) {
                if (!$DB->record_exists('scheduler_slots', ['id' => $listed->id])) {
                    continue;
                }
                $slot = $scheduler->get_slot($listed->id);
                $appointments = array_map(fn($appointment) => $appointment->get_data(), $slot->get_appointments());
                if (!$rules->can_edit_slot($slot) || ($onlyunused && $appointments)) {
                    $kept++;
                    continue;
                }
                \mod_scheduler\event\slot_deleted::create_from_slot($slot, $action)->trigger();
                $slot->delete();
                $deleted[] = [$slot, $appointments];
            }

            return $deleted;
        });
        $cnt = count($deleted);
        foreach ($deleted as [$slot, $appointments]) {
            booking::notify_students_of_removal($scheduler, $slot, $appointments);
        }
    }

    if ($kept > 0) {
        \core\notification::warning(get_string('slotsnotdeleted', 'scheduler', $kept));
    }

    if ($cnt == 1) {
        $message = get_string('oneslotdeleted', 'scheduler');
    } else {
        $message = get_string('slotsdeleted', 'scheduler', $cnt);
    }

    $messagetype = ($cnt > 0) ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_INFO;
    \core\notification::add($message, $messagetype);
    redirect($returnurl);
}

/**
 * Check the request of one of the teacher's form screens before the screen loads anything else, and return what it
 * acts on.
 *
 * The ids come from the request and are each checked against the rule of the screen: the slot must be one the user
 * may edit, the student one the user may schedule, the group one the user may schedule as a group, every message
 * recipient a student the user may schedule. A screen not listed here needs no check beyond view.php's.
 *
 * @param string $action the requested screen ('what' parameter)
 * @param string $subaction the requested step of the screen ('subaction' parameter)
 * @param scheduler $scheduler the scheduler of the page
 * @param scheduler_permissions $permissions permissions of the current user in the scheduler
 * @param rules $rules rules of the current user in the scheduler
 * @return stdClass with, depending on the screen, 'slot' (slot), 'student' (user record), 'group' (group record),
 *         'members' (user records keyed by id) and 'recipients' (user records keyed by id)
 * @throws moodle_exception nopermissions, invaliduser or invalidgroupid
 */
function scheduler_teacher_require_screen(
    string $action,
    string $subaction,
    scheduler $scheduler,
    scheduler_permissions $permissions,
    rules $rules
): stdClass {
    $result = new stdClass();
    switch ($action) {
        case 'addslot':
        case 'addsession':
            $permissions->ensure($permissions->can_edit_own_slots());
            break;
        case 'updateslot':
            $result->slot = $scheduler->get_slot(required_param('slotid', PARAM_INT));
            $rules->require_editable_slot($result->slot);
            break;
        case 'schedule':
            $permissions->ensure($permissions->can_edit_own_slots());
            if ($subaction === 'dochooseslot') {
                $result->slot = $scheduler->get_slot(required_param('slotid', PARAM_INT));
                $rules->require_editable_slot($result->slot);
            }
            $studentid = required_param('studentid', PARAM_INT);
            $result->student = $rules->require_schedulable_students([$studentid])[$studentid];
            break;
        case 'schedulegroup':
            $permissions->ensure($permissions->can_edit_own_slots());
            $groupid = required_param('groupid', PARAM_INT);
            $result->group = $rules->require_schedulable_group($groupid);
            $result->members = $rules->get_schedulable_group_members($groupid);
            if ($subaction === 'dochooseslot') {
                $result->slot = $scheduler->get_slot(required_param('slotid', PARAM_INT));
                $rules->require_editable_slot($result->slot);
            }
            break;
        case 'sendmessage':
            $permissions->ensure($permissions->can_edit_own_slots());
            $recipientids = explode(',', required_param('recipients', PARAM_SEQUENCE));
            $result->recipients = $rules->require_message_recipients($recipientids);
            break;
    }
    return $result;
}

/**
 * The destructive actions, each with the string of its confirmation message, its button and the button's component.
 *
 * @return array action => [message key, button string key, button string component]
 */
function scheduler_teacher_confirmable_actions(): array {
    return [
        'deleteslot' => ['confirmdelete-one', 'delete', ''],
        'deleteslots' => ['confirmdelete-selected', 'delete', ''],
        'deleteall' => ['confirmdelete-all', 'delete', ''],
        'deleteunused' => ['confirmdelete-myunused', 'delete', ''],
        'deleteallunused' => ['confirmdelete-unused', 'delete', ''],
        'deleteonlymine' => ['confirmdelete-mine', 'delete', ''],
        'revokeall' => ['confirmrevoke', 'revoke', 'scheduler'],
    ];
}

/**
 * The actions of the switch in {@see scheduler_teacher_action()}: the ones that change state, each needing a session key.
 *
 * Any other action of the page only opens a form (addslot, addsession, updateslot, schedule, schedulegroup, sendmessage,
 * ...), reached by a link without a key; its form posts its own key and the screen check
 * ({@see scheduler_teacher_require_screen()}) decides who may open it.
 *
 * @return string[] action names
 */
function scheduler_teacher_state_changing_actions(): array {
    return array_merge(
        array_keys(scheduler_teacher_confirmable_actions()),
        ['saveseen', 'allowgroup', 'forbidgroup', 'markasseennow']
    );
}

/**
 * Whether the request carries the confirmation of a destructive action: a POST holding confirm=1.
 *
 * A link (GET) never confirms, whatever its query string says; the session key of the POST is checked by the action.
 *
 * @return bool
 */
function scheduler_teacher_is_confirmed(): bool {
    return !empty($_POST['confirm']) && (int) $_POST['confirm'] === 1;
}

/**
 * The confirmation page of a destructive action: the message with a button that posts the action, and a cancel link.
 *
 * Its address carries no session key, so following a link to it changes nothing; the button's form posts the key.
 *
 * @param string $action the requested action ('what' parameter)
 * @param moodle_url $viewurl the view, where cancelling returns to; also the address the button posts to
 * @param int $bookings the bookings that would be deleted with the slots, named in the message when there are any
 * @return string|null the markup, null when the action asks no confirmation
 */
function scheduler_teacher_confirmation(string $action, moodle_url $viewurl, int $bookings = 0): ?string {
    global $OUTPUT;

    $confirmable = scheduler_teacher_confirmable_actions();
    if (!isset($confirmable[$action])) {
        return null;
    }
    [$messagekey, $buttonkey, $buttoncomponent] = $confirmable[$action];

    $params = ['what' => $action, 'confirm' => 1];
    if ($action === 'deleteslot' || $action === 'revokeall') {
        $params['slotid'] = required_param('slotid', PARAM_INT);
    } else if ($action === 'deleteslots') {
        $params['items'] = required_param('items', PARAM_SEQUENCE);
    }
    $continue = new single_button(
        new moodle_url($viewurl, $params),
        get_string($buttonkey, $buttoncomponent),
        'post'
    );
    $message = get_string($messagekey, 'scheduler');
    if ($bookings > 0) {
        $message .= html_writer::tag('p', get_string('confirmdelete-bookings', 'scheduler', $bookings), ['class' => 'mt-3']);
    }
    return $OUTPUT->confirm($message, $continue, $viewurl);
}

/**
 * The slots one of the delete actions would delete, read from the request and checked against the user's permissions.
 *
 * @param string $action the requested action ('what' parameter)
 * @param scheduler $scheduler the scheduler of the page
 * @param scheduler_permissions $permissions permissions of the current user in the scheduler
 * @return \mod_scheduler\model\slot[]|null null when the action deletes no slots
 * @throws moodle_exception nopermissions
 */
function scheduler_teacher_slots_to_delete(
    string $action,
    scheduler $scheduler,
    scheduler_permissions $permissions
): ?array {
    global $USER;

    switch ($action) {
        case 'deleteslot':
            $slot = $scheduler->get_slot(required_param('slotid', PARAM_INT));
            $permissions->ensure($permissions->can_edit_slot($slot));
            return [$slot];
        case 'deleteslots':
            $slots = [];
            foreach (explode(",", required_param('items', PARAM_SEQUENCE)) as $slotid) {
                if ($slotid > 0) {
                    $slot = $scheduler->get_slot($slotid);
                    $permissions->ensure($permissions->can_edit_slot($slot));
                    $slots[] = $slot;
                }
            }
            return $slots;
        case 'deleteall':
            $permissions->ensure($permissions->can_edit_all_slots());
            // Only the slots the user's list shows: in separate groups, those of teachers in the user's groups.
            $slots = array_filter($scheduler->get_all_slots(), fn($slot) => $permissions->slot_in_scope($slot));
            // Nor a slot holding a booking of a student out of those groups, which the user may not edit.
            return array_filter($slots, fn($slot) => $permissions->all_appointments_in_scope($slot));
        case 'deleteunused':
            $permissions->ensure($permissions->can_edit_own_slots());
            return $scheduler->get_slots_without_appointment($USER->id);
        case 'deleteallunused':
            $permissions->ensure($permissions->can_edit_all_slots());
            return array_filter(
                $scheduler->get_slots_without_appointment(),
                fn($slot) => $permissions->slot_in_scope($slot)
            );
        case 'deleteonlymine':
            $permissions->ensure($permissions->can_edit_own_slots());
            return $scheduler->get_slots_for_teacher($USER->id);
    }
    return null;
}

/**
 * Perform one of the teacher's confirmed actions on slots and appointments, then redirect.
 *
 * Every case reads its ids from the request and checks them against the slot or student they load, through the
 * permission or rules function named in it, before anything is written. An action not listed here does nothing.
 * A destructive action ({@see scheduler_teacher_confirmable_actions()}) runs only on a POST that confirms it
 * ({@see scheduler_teacher_is_confirmed()}) with the session key; any other request for it only gets the
 * confirmation page back, which counts the bookings that would go, and changes nothing. A slot the user may not delete
 * is refused there already.
 *
 * @param string $action the requested action ('what' parameter)
 * @param scheduler $scheduler the scheduler of the page
 * @param scheduler_permissions $permissions permissions of the current user in the scheduler
 * @param moodle_url $viewurl the URL to redirect to after the action has been performed
 * @return string|null the confirmation page's markup to print instead of acting, null when the action ran or is none
 */
function scheduler_teacher_action(
    string $action,
    scheduler $scheduler,
    scheduler_permissions $permissions,
    moodle_url $viewurl
): ?string {
    global $DB;

    if (!scheduler_teacher_is_confirmed()) {
        $slots = scheduler_teacher_slots_to_delete($action, $scheduler, $permissions) ?? [];
        $bookings = 0;
        foreach (array_chunk(array_map(fn($slot) => (int) $slot->id, $slots), 1000) as $slotids) {
            [$insql, $params] = $DB->get_in_or_equal($slotids);
            $bookings += $DB->count_records_select('scheduler_appointment', "slotid $insql", $params);
        }
        $confirmation = scheduler_teacher_confirmation($action, $viewurl, $bookings);
        if ($confirmation !== null) {
            return $confirmation;
        }
    }

    if (!in_array($action, scheduler_teacher_state_changing_actions(), true)) {
        return null;
    }
    require_sesskey();

    switch ($action) {
        /************************************ Deleting slots ***********************************************/
        case 'deleteslot':
        case 'deleteslots':
        case 'deleteall':
        case 'deleteonlymine':
            scheduler_action_delete_slots(
                scheduler_teacher_slots_to_delete($action, $scheduler, $permissions),
                $action,
                $viewurl
            );
            break;
        /************************************ Deleting unused slots *************************************************/
        case 'deleteunused':
        case 'deleteallunused':
            scheduler_action_delete_slots(
                scheduler_teacher_slots_to_delete($action, $scheduler, $permissions),
                $action,
                $viewurl,
                true
            );
            break;
        /************************************ Students were seen ***************************************************/
        case 'saveseen':
            $slotid = required_param('slotid', PARAM_INT);
            $seen = optional_param_array('seen', [], PARAM_INT);

            // Under the booking lock, with the slot and its appointments read inside it.
            booking::with_lock($scheduler, function () use ($scheduler, $permissions, $slotid, $seen) {
                $slot = $scheduler->get_slot($slotid);
                $permissions->ensure($permissions->slot_in_scope($slot));
                foreach ($slot->get_appointments() as $app) {
                    // The list showed only the bookings in scope: another group's student keeps the stored flag.
                    if (!$permissions->appointment_in_scope($app)) {
                        continue;
                    }
                    $permissions->ensure($permissions->can_edit_attended($app));
                    $app->attended = (in_array($app->id, $seen)) ? 1 : 0;
                    $app->timemodified = time();
                }

                $slot->save();
            });
            redirect($viewurl);
            break;
        /************************************ Revoking all appointments to a slot ***************************************/
        case 'revokeall':
            $slotid = required_param('slotid', PARAM_INT);

            // The appointments are read, removed and saved under the booking lock; the mail goes out after it.
            [$slot, $removedappointments] = booking::with_lock(
                $scheduler,
                function () use ($scheduler, $permissions, $slotid) {
                    $slot = $scheduler->get_slot($slotid);
                    $permissions->ensure($permissions->can_edit_slot($slot));

                    $removedappointments = [];
                    foreach ($slot->get_appointments() as $app) {
                        $removedappointments[] = $app->get_data();
                        $slot->remove_appointment($app);
                    }

                    $slot->save();
                    return [$slot, $removedappointments];
                }
            );

            booking::notify_students_of_removal($scheduler, $slot, $removedappointments);

            foreach ($removedappointments as $appointment) {
                \mod_scheduler\course_group_helper::remove_booked_students($slot, $appointment);
            }

            redirect($viewurl);
            break;

        /************************************ Toggling to unlimited group ***************************************/
        case 'allowgroup':
            $slotid = required_param('slotid', PARAM_INT);
            $slot = $scheduler->get_slot($slotid);
            $permissions->ensure($permissions->can_edit_slot($slot));

            $slot->exclusivity = 0;
            $slot->save();
            redirect($viewurl);
            break;

        /************************************ Toggling to single student ******************************************/
        case 'forbidgroup':
            $slotid = required_param('slotid', PARAM_INT);

            // The bookings are counted and the exclusivity written under the booking lock, on the slot read inside it.
            booking::with_lock($scheduler, function () use ($scheduler, $slotid) {
                $slot = $scheduler->get_slot($slotid);
                rules::for_current_user($scheduler)->require_forbidgroup_allowed($slot);

                $slot->exclusivity = 1;
                $slot->save();
            });
            redirect($viewurl);
            break;

        /************************************ Mark as seen now *******************************************************/
        case 'markasseennow':
            $permissions->ensure($permissions->can_edit_own_slots());
            $studentid = required_param('studentid', PARAM_INT);
            rules::for_current_user($scheduler)->require_schedulable_students([$studentid]);

            // The attended appointment is created under the booking lock, like every other write of the flag.
            $slotid = booking::with_lock($scheduler, function () use ($scheduler, $studentid) {
                global $DB, $USER;

                $newslot = new stdClass();
                $newslot->schedulerid = $scheduler->id;
                $newslot->teacherid = $USER->id;
                $newslot->starttime = time();
                $newslot->duration = $scheduler->defaultslotduration;
                $newslot->exclusivity = 1;
                $newslot->notes = '';
                $newslot->notesformat = FORMAT_HTML;
                $newslot->visibility = $scheduler->visibility;
                $newslot->hideuntil = time();
                $newslot->appointmentlocation = '';
                $newslot->emaildate = 0;
                $newslot->timemodified = time();
                $slotid = $DB->insert_record('scheduler_slots', $newslot);

                $appointment = new stdClass();
                $appointment->slotid = $slotid;
                $appointment->studentid = $studentid;
                $appointment->attended = 1;
                $appointment->appointmentnote = '';
                $appointment->appointmentnoteformat = FORMAT_HTML;
                $appointment->teachernote = '';
                $appointment->teachernoteformat = FORMAT_HTML;
                $appointment->timecreated = time();
                $appointment->timemodified = time();
                $DB->insert_record('scheduler_appointment', $appointment);

                return $slotid;
            });

            $slot = $scheduler->get_slot($slotid);
            \mod_scheduler\event\slot_added::create_from_slot($slot)->trigger();

            redirect($viewurl);
            break;
    }
    return null;
}

// Any action handled here issues a redirect when finished, except a destructive one not yet confirmed: that prints its
// confirmation page. The session key is required by the action itself.
$confirmation = scheduler_teacher_action($action, $scheduler, $permissions, $viewurl);
if ($confirmation !== null) {
    echo $output->header();
    echo $confirmation;
    echo $output->footer();
    die;
}
