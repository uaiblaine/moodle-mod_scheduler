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
 * Slot-related forms of the scheduler module (using Moodle formslib)
 *
 * @package    mod_scheduler
 * @copyright  2013 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_scheduler\course_group_helper;
use mod_scheduler\local\teacher\rules;
use mod_scheduler\local\teacher\session_size;
use mod_scheduler\local\teacher\slot_changed_exception;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\permissions_manager;

require_once($CFG->libdir . '/formslib.php');

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

/**
 * Base class for slot-related forms
 *
 * @package    mod_scheduler
 * @copyright  2013 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class scheduler_slotform_base extends moodleform
{
    /**
     * @var scheduler the scheduler that this form refers to
     */
    protected $scheduler;

    /**
     * @var array user groups to filter for
     */
    protected $usergroups;

    /**
     * @var bool does this form have a duration field?
     */
    protected $hasduration = false;

    /**
     * @var array options for note fields
     */
    protected $noteoptions;

    /**
     * Create a new form
     *
     * @param mixed $action the action attribute for the form
     * @param scheduler $scheduler
     * @param object $cm unused
     * @param array $usergroups groups to filter for
     * @param array $customdata
     */
    public function __construct(
        $action,
        scheduler $scheduler,
        $cm,
        $usergroups,
        $customdata = null
    ) {
        $this->scheduler = $scheduler;
        $this->usergroups = $usergroups;
        $this->noteoptions = ['trusttext' => false, 'maxfiles' => -1, 'maxbytes' => 0,
                                   'context' => $scheduler->get_context(), 'subdirs' => false, ];

        parent::__construct($action, $customdata);
    }

    /**
     * Add basic fields to this form. To be used in definition() methods of subclasses.
     */
    protected function add_base_fields() {

        global $CFG, $USER;

        $mform = $this->_form;

        // Exclusivity.
        $exclgroup = [];

        $exclgroup[] = $mform->createElement('text', 'exclusivity', '', ['size' => '10']);
        $mform->setType('exclusivity', PARAM_INTEGER);
        $mform->setDefault('exclusivity', 1);

        $exclgroup[] = $mform->createElement('advcheckbox', 'exclusivityenable', '', get_string('enable'));
        $mform->setDefault('exclusivityenable', 1);
        $mform->disabledIf('exclusivity', 'exclusivityenable', 'eq', 0);

        $mform->addGroup($exclgroup, 'exclusivitygroup', get_string('maxstudentsperslot', 'scheduler'), ' ', false);
        $mform->addHelpButton('exclusivitygroup', 'exclusivity', 'scheduler');

        // Location of the appointment.
        $mform->addElement('text', 'appointmentlocation', get_string('location', 'scheduler'), ['size' => '30']);
        $mform->setType('appointmentlocation', PARAM_TEXT);
        $mform->addRule('appointmentlocation', get_string('error'), 'maxlength', 255);
        $mform->setDefault('appointmentlocation', $this->scheduler->get_last_location($USER));
        $mform->addHelpButton('appointmentlocation', 'location', 'scheduler');

        // Optional meeting link.
        $mform->addElement('text', 'meetingurl', get_string('meetingurl', 'scheduler'), ['size' => '60']);
        $mform->setType('meetingurl', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('meetingurl', 'meetingurl', 'scheduler');

        // Choose the teacher (if allowed).
        $context = $this->scheduler->get_context();
        $canschedule = permissions_manager::holds('mod/scheduler:canscheduletootherteachers', $context, (int) $USER->id);
        if ($canschedule) {
            $teachername = $this->scheduler->get_teacher_name();
            // The list the save accepts ({@see rules::resolve_slot_teacher()}).
            $teachers = rules::for_current_user($this->scheduler)->get_assignable_teachers();
            $teachersmenu = [];
            if ($teachers) {
                foreach ($teachers as $teacher) {
                    $teachersmenu[$teacher->id] = fullname($teacher);
                }

                $mform->addElement('select', 'teacherid', $teachername, $teachersmenu);
                $mform->addRule('teacherid', get_string('noteacherforslot', 'scheduler'), 'required');
                $mform->setDefault('teacherid', $USER->id);
            } else {
                $mform->addElement('static', 'teacherid', $teachername, get_string('noteachershere', 'scheduler', $teachername));
            }

            $mform->addHelpButton('teacherid', 'bookwithteacher', 'scheduler');
        } else {
            $mform->addElement('hidden', 'teacherid');
            $mform->setDefault('teacherid', $USER->id);
            $mform->setType('teacherid', PARAM_INT);
        }
    }

    /**
     * Add an input field for a number of minutes
     *
     * @param string $name field name
     * @param string $label language key for field label
     * @param int $defaultval default value
     * @param string $minuteslabel language key for suffix "minutes"
     */
    protected function add_minutes_field($name, $label, $defaultval, $minuteslabel = 'minutes') {
        $mform = $this->_form;
        $group = [];
        $group[] =& $mform->createElement('text', $name, '', ['size' => 5]);
        $group[] =& $mform->createElement('static', $name . 'mintext', '', get_string($minuteslabel, 'scheduler'));
        $mform->addGroup($group, $name . 'group', get_string($label, 'scheduler'), [' '], false);
        $mform->setType($name, PARAM_INT);
        $mform->setDefault($name, $defaultval);
    }

    /**
     * Add the duration field to the form.
     * @param string $minuteslabel language key for the "minutes" label
     */
    protected function add_duration_field($minuteslabel = 'minutes') {
        $this->add_minutes_field('duration', 'duration', $this->scheduler->defaultslotduration, $minuteslabel);
        $this->hasduration = true;
    }

    /**
     * Adds the member visibility field to the slot form.
     *
     * @return void
     * @throws coding_exception
     */
    protected function add_visibility_field(): void {
        $mform = $this->_form;

        $mform->addElement('select', 'visibility', get_string('slotvisibility', 'scheduler'), $this->get_visibilities());
        $mform->setType('visibility', PARAM_INT);
        $mform->setDefault('visibility', $this->scheduler->visibility);
        $mform->addHelpButton('visibility', 'slotvisibility', 'scheduler');
    }

    /**
     * Options of the member visibility select.
     *
     * Same list as {@see mod_scheduler_mod_form::get_visibilities()}.
     *
     * @return array SCHEDULER_VISIBILITY_* constant (lib.php) => localised label.
     * @throws coding_exception
     */
    protected function get_visibilities(): array {
        return [
            SCHEDULER_VISIBILITY_ALL => get_string('visibility_all', 'scheduler'),
            SCHEDULER_VISIBILITY_ANONYMOUS => get_string('visibility_anonymous', 'scheduler'),
            SCHEDULER_VISIBILITY_SLOT => get_string('visibility_slot', 'scheduler'),
        ];
    }

    /**
     * Form validation
     *
     * @param array $data array of ("fieldname"=>value) of submitted data
     * @param array $files array of uploaded files "element_name"=>tmp_file_path
     * @return array of "element_name"=>"error_description" if there are errors,
     *         or an empty array if everything is OK (true allowed for backwards compatibility too).
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $meetingurl = $data['meetingurl'] ?? '';

        if ($meetingurl != '') {
            if (\core_text::strlen($meetingurl) > \mod_scheduler\local\meeting_url::MAX_LENGTH) {
                $errors['meetingurl'] = get_string('meetingurltoolong', 'scheduler');
            } else if (\mod_scheduler\local\meeting_url::clean($meetingurl) !== $meetingurl) {
                $errors['meetingurl'] = get_string('invalidmeetingurl', 'scheduler');
            }
        }

        // Check duration for valid range.
        if ($this->hasduration) {
            $limits = ['min' => 1, 'max' => 24 * 60];
            if ($data['duration'] < $limits['min'] || $data['duration'] > $limits['max']) {
                $errors['durationgroup'] = get_string('durationrange', 'scheduler', $limits);
            }
        }

        return $errors;
    }
}

/**
 * Slot edit form
 *
 * @package    mod_scheduler
 * @copyright  2013 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_editslot_form extends scheduler_slotform_base
{
    /**
     * @var int id of the slot being edited
     */
    protected $slotid;

    /**
     * Form definition
     */
    protected function definition() {

        global $DB, $output;

        $mform = $this->_form;
        $this->slotid = 0;
        if (isset($this->_customdata['slotid'])) {
            $this->slotid = $this->_customdata['slotid'];
        }

        $timeoptions = null;
        if (isset($this->_customdata['timeoptions'])) {
            $timeoptions = $this->_customdata['timeoptions'];
        }

        // Start date/time of the slot.
        $mform->addElement('date_time_selector', 'starttime', get_string('date', 'scheduler'), $timeoptions);
        $mform->setDefault('starttime', time());
        $mform->addHelpButton('starttime', 'choosingslotstart', 'scheduler');

        // Duration of the slot.
        $this->add_duration_field();

        // Ignore conflict checkbox.
        $mform->addElement('checkbox', 'ignoreconflicts', get_string('ignoreconflicts', 'scheduler'));
        $mform->setDefault('ignoreconflicts', false);
        $mform->addHelpButton('ignoreconflicts', 'ignoreconflicts', 'scheduler');

        // Common fields.
        $this->add_base_fields();

        // Display slot from this date.
        $mform->addElement('date_selector', 'hideuntil', get_string('displayfrom', 'scheduler'));
        $mform->setDefault('hideuntil', time());

        // Member visibility.
        $this->add_visibility_field();

        // Send e-mail reminder?
        $mform->addElement(
            'date_selector',
            'emaildate',
            get_string('emailreminderondate', 'scheduler'),
            ['optional'  => true]
        );
        $mform->setDefault('remindersel', -1);

        // Slot comments.
        $mform->addElement(
            'editor',
            'notes_editor',
            get_string('comments', 'scheduler'),
            ['rows' => 3, 'columns' => 60],
            $this->noteoptions
        );
        $mform->setType('notes', PARAM_RAW); // Must be PARAM_RAW for rich text editor content.

        // Group ID.
        $mform->addElement('hidden', 'bookinggroupid', 0);
        $mform->setType('bookinggroupid', PARAM_INT);

        // Appointments.

        $repeatarray = [];
        $grouparray = [];
        $repeatarray[] = $mform->createElement('header', 'appointhead', get_string('appointmentno', 'scheduler', '{no}'));

        // Choose student.
        $label = new \mod_scheduler\local\teacher\student_label((int) $this->scheduler->id, (int) $this->slotid);
        $options = [
                'ajax' => 'mod_scheduler/studentid',
                'valuehtmlcallback' => $label,
                'scheduler' => $this->scheduler->id,
        ];
        $grouparray[] = $mform->createElement('autocomplete', 'studentid', '', [], $options);
        $grouparray[] = $mform->createElement('hidden', 'appointid', 0);

        // Seen tickbox.
        $grouparray[] = $mform->createElement('static', 'attendedlabel', '', get_string('seen', 'scheduler'));
        $grouparray[] = $mform->createElement('checkbox', 'attended');

        // Grade.
        if ($this->scheduler->scale != 0) {
            $gradechoices = $output->grading_choices($this->scheduler);
            $grouparray[] = $mform->createElement('static', 'attendedlabel', '', get_string('grade', 'scheduler'));
            $grouparray[] = $mform->createElement('select', 'grade', '', $gradechoices);
        }

        $repeatarray[] = $mform->createElement('group', 'studgroup', get_string('student', 'scheduler'), $grouparray, null, false);

        // Appointment notes, visible to teacher and/or student.

        if ($this->scheduler->uses_appointmentnotes()) {
            $repeatarray[] = $mform->createElement(
                'editor',
                'appointmentnote_editor',
                get_string('appointmentnote', 'scheduler'),
                ['rows' => 3, 'columns' => 60],
                $this->noteoptions
            );
        }

        if ($this->scheduler->uses_teachernotes()) {
            $repeatarray[] = $mform->createElement(
                'editor',
                'teachernote_editor',
                get_string('teachernote', 'scheduler'),
                ['rows' => 3, 'columns' => 60],
                $this->noteoptions
            );
        }

        // Tickbox to remove the student.
        $repeatarray[] = $mform->createElement('advcheckbox', 'deletestudent', '', get_string('deleteonsave', 'scheduler'));

        if (isset($this->_customdata['repeats'])) {
            $repeatno = $this->_customdata['repeats'];
        } else if ($this->slotid) {
            $repeatno = $DB->count_records('scheduler_appointment', ['slotid' => $this->slotid]);
            $repeatno += 1;
        } else {
            $repeatno = 1;
        }

        $repeateloptions = [];
        $repeateloptions['appointid']['type'] = PARAM_INT;
        $repeateloptions['studentid']['disabledif'] = ['appointid', 'neq', 0];
        $nostudcheck = ['studentid', 'eq', 0];
        $repeateloptions['attended']['disabledif'] = $nostudcheck;
        $repeateloptions['appointmentnote_editor']['disabledif'] = $nostudcheck;
        $repeateloptions['teachernote_editor']['disabledif'] = $nostudcheck;
        $repeateloptions['grade']['disabledif'] = $nostudcheck;
        $repeateloptions['deletestudent']['disabledif'] = $nostudcheck;
        $repeateloptions['appointhead']['expanded'] = true;

        $this->repeat_elements(
            $repeatarray,
            $repeatno,
            $repeateloptions,
            'appointment_repeats',
            'appointment_add',
            1,
            get_string('addappointment', 'scheduler')
        );

        $this->add_action_buttons();
    }

    /**
     * Form validation
     *
     * @param array $data array of ("fieldname"=>value) of submitted data
     * @param array $files array of uploaded files "element_name"=>tmp_file_path
     * @return array of "element_name"=>"error_description" if there are errors,
     *         or an empty array if everything is OK (true allowed for backwards compatibility too).
     */
    public function validation($data, $files) {
        global $output;

        $errors = parent::validation($data, $files);
        $rules = rules::for_current_user($this->scheduler);

        // Disabled autocomplete fields can export a one-element array.
        $studentids = [];
        for ($i = 0; $i < $data['appointment_repeats']; $i++) {
            $studentids[$i] = self::posted_student($data['studentid'][$i] ?? 0);
        }

        // A new appointment takes only a student the teacher is offered; the student of an existing one is frozen.
        for ($i = 0; $i < $data['appointment_repeats']; $i++) {
            $isnew = empty($data['appointid'][$i]) && empty($data['deletestudent'][$i]);
            if ($isnew && $studentids[$i] > 0 && !$rules->is_schedulable_student($studentids[$i])) {
                $errors['studgroup[' . $i . ']'] = get_string('invaliduser', 'error');
            }
        }

        // Check number of appointments vs exclusivity.
        $numappointments = 0;
        for ($i = 0; $i < $data['appointment_repeats']; $i++) {
            if ($studentids[$i] > 0 && empty($data['deletestudent'][$i])) {
                $numappointments++;
            }
        }

        if ($data['exclusivityenable'] && $data['exclusivity'] <= 0) {
            $errors['exclusivitygroup'] = get_string('exclusivitypositive', 'scheduler');
        } else if ($data['exclusivityenable'] && $numappointments > $data['exclusivity']) {
            $errors['exclusivitygroup'] = get_string('exclusivityoverload', 'scheduler', $numappointments);
        }

        // Avoid empty slots starting in the past.
        if ($numappointments == 0 && $data['starttime'] < time()) {
            $errors['starttime'] = get_string('startpast', 'scheduler');
        }

        // Check whether students have been selected several times.
        $selectedstudents = [];
        for ($i = 0; $i < $data['appointment_repeats']; $i++) {
            $studentid = $studentids[$i];

            // Ignore empty appointments and appointments being deleted.
            if ($studentid <= 0 || !empty($data['deletestudent'][$i])) {
                continue;
            }

            if (isset($selectedstudents[$studentid])) {
                $j = $selectedstudents[$studentid];
                $message = get_string('studentmultiselect', 'scheduler');
                $errors['studgroup[' . $i . ']'] = $message;
                $errors['studgroup[' . $j . ']'] = $message;
            } else {
                $selectedstudents[$studentid] = $i;
            }
        }

        $teacherid = 0;
        try {
            $existing = $this->slotid ? $this->scheduler->get_slot($this->slotid) : null;
            $teacherid = $rules->resolve_slot_teacher($data['teacherid'] ?? 0, $existing);
        } catch (\moodle_exception $e) {
            $errors['teacherid'] = $e->getMessage();
        }

        if (!isset($data['ignoreconflicts']) && $teacherid) {
            /* Avoid overlapping slots by warning the user */
            $conflicts = $this->scheduler->get_conflicts(
                $data['starttime'],
                $data['starttime'] + $data['duration'] * 60,
                $teacherid,
                0,
                SCHEDULER_ALL,
                $this->slotid
            );

            if (count($conflicts) > 0) {
                $cl = new scheduler_conflict_list();
                $cl->add_conflicts($rules->visible_conflicts($conflicts, (int) $teacherid));

                $msg = get_string('slotwarning', 'scheduler');
                $msg .= $output->render($cl);
                $msg .= $output->doc_link('mod/scheduler/conflict', '', true);

                $errors['starttime'] = $msg;
            }
        }

        return $errors;
    }

    /**
     * The student id of one appointment row; a disabled autocomplete exports a one-element array.
     *
     * @param mixed $value posted value
     * @return int
     */
    protected static function posted_student($value): int {
        if (is_array($value)) {
            $value = reset($value);
        }
        return (int) $value;
    }

    /**
     * The draft item id a repeated note editor posted, or 0 when the form was not submitted.
     *
     * The repeated editors post `<element>[<i>][itemid]`, which file_get_submitted_draft_itemid() cannot read (it
     * reads one level, under the note's name). The value comes from the form's own submission, which moodleform
     * accepts only with the session key.
     *
     * @param string $element 'appointmentnote_editor' or 'teachernote_editor'
     * @param int $i the repeat index
     * @return int
     */
    protected function submitted_note_draftid(string $element, int $i): int {
        $posted = $this->_form->getSubmitValue($element);
        if (!is_array($posted) || !isset($posted[$i]['itemid']) || is_array($posted[$i]['itemid'])) {
            return 0;
        }
        return (int) clean_param($posted[$i]['itemid'], PARAM_INT);
    }

    /**
     * Fill the form data from an existing slot
     *
     * A submitted form keeps the rows it was opened with, whatever was booked or cancelled meanwhile: each booking fills
     * the row that posted its id, and a booking the form does not know gets no row.
     *
     * @param slot $slot
     * @return stdClass form data
     */
    public function prepare_formdata(slot $slot) {

        $context = $slot->get_scheduler()->get_context();

        $data = $slot->get_data();
        $data->exclusivityenable = ($data->exclusivity > 0);

        $data = file_prepare_standard_editor(
            $data,
            "notes",
            $this->noteoptions,
            $context,
            'mod_scheduler',
            'slotnote',
            $slot->id
        );
        $data->notes = [];
        $data->notes['text'] = $slot->notes;
        $data->notes['format'] = $slot->notesformat;

        if ($slot->emaildate < 0) {
            $data->emaildate = 0;
        }

        $postedids = $this->_form->getSubmitValue('appointid');
        foreach ($slot->get_appointments() as $i => $appointment) {
            if (is_array($postedids)) {
                $i = array_search((int) $appointment->id, array_map('intval', array_filter($postedids, 'is_scalar')), true);
            }
            if ($i === false || !$this->_form->elementExists('studgroup[' . $i . ']')) {
                continue;
            }

            $data->appointid[$i] = $appointment->id;
            $data->studentid[$i] = $appointment->studentid;

            // Display the student of an existing appointment as read-only.
            $group = $this->_form->getElement('studgroup[' . $i . ']');
            foreach ($group->getElements() as $element) {
                if ($element->getName() == 'studentid[' . $i . ']') {
                    $element->freeze();
                }
            }

            $data->attended[$i] = $appointment->attended;

            // Each note's files are copied into a draft area only when definition() adds its editor.
            if ($this->scheduler->uses_appointmentnotes()) {
                $draftid = $this->submitted_note_draftid('appointmentnote_editor', $i);
                $currenttext = file_prepare_draft_area(
                    $draftid,
                    $context->id,
                    'mod_scheduler',
                    'appointmentnote',
                    $appointment->id,
                    $this->noteoptions,
                    $appointment->appointmentnote
                );
                $data->appointmentnote_editor[$i] = ['text' => $currenttext,
                        'format' => $appointment->appointmentnoteformat,
                        'itemid' => $draftid, ];
            }

            if ($this->scheduler->uses_teachernotes()) {
                $draftid = $this->submitted_note_draftid('teachernote_editor', $i);
                $currenttext = file_prepare_draft_area(
                    $draftid,
                    $context->id,
                    'mod_scheduler',
                    'teachernote',
                    $appointment->id,
                    $this->noteoptions,
                    $appointment->teachernote
                );
                $data->teachernote_editor[$i] = ['text' => $currenttext,
                        'format' => $appointment->teachernoteformat,
                        'itemid' => $draftid, ];
            }

            $data->grade[$i] = $appointment->grade;
        }

        return $data;
    }

    /**
     * Save a slot object, updating it with data from the form
     *
     * The teacher, the students of new appointments, the booking group and the appointments named are checked
     * against what this user is offered before anything is written, and so are the free places and the students already
     * booked, which may have changed since the form was opened. The students removed are told after the lock is released.
     *
     * @param int $slotid
     * @param mixed $data form data
     * @return slot the updated slot
     * @throws moodle_exception nopermissions, invaliduser, invalidgroupid or invalidrecord on a refused value
     * @throws slot_changed_exception when a new student already has a booking or no place left, or a booking of the form
     *         was cancelled meanwhile; nothing is written
     */
    public function save_slot($slotid, $data) {
        // Appointments are added, removed and marked attended here: under the booking lock, with the slot read inside it.
        [$slot, $before, $removed] = \mod_scheduler\local\booking::with_lock(
            $this->scheduler,
            fn() => $this->save_slot_locked($slotid, $data)
        );
        if ($removed) {
            \mod_scheduler\local\booking::notify_students_of_removal($this->scheduler, $before, $removed);
        }
        return $slot;
    }

    /**
     * Refuse new students the slot has no place for, or who have a booking in it, counting the bookings it has now.
     *
     * A request that adds nobody passes: a slot already over its limit stays editable.
     *
     * @param slot $slot the slot as read under the booking lock
     * @param int[] $newstudents
     * @param int[] $removedids ids of the appointments the same request removes
     * @param int $limit places of the slot after the save, 0 for no limit
     * @throws slot_changed_exception
     */
    private function require_places(slot $slot, array $newstudents, array $removedids, int $limit): void {
        $booked = [];
        foreach ($slot->get_appointments() as $appointment) {
            if (!in_array((int) $appointment->id, $removedids, true)) {
                $booked[] = (int) $appointment->studentid;
            }
        }
        foreach ($newstudents as $studentid) {
            if (in_array($studentid, $booked, true) || ($limit > 0 && count($booked) >= $limit)) {
                throw new slot_changed_exception();
            }
            $booked[] = $studentid;
        }
    }

    /**
     * The checks and writes of {@see save_slot()}, run while the booking lock is held.
     *
     * @param int $slotid
     * @param mixed $data form data
     * @return array [the updated slot, the slot as it was (null for a new one), the data of the appointments removed]
     * @throws moodle_exception see {@see save_slot()}
     */
    private function save_slot_locked($slotid, $data) {
        global $DB;

        $context = $this->scheduler->get_context();
        $rules = rules::for_current_user($this->scheduler);

        if ($slotid) {
            $slot = $this->scheduler->get_slot($slotid);
            $rules->require_editable_slot($slot);
            $before = $this->scheduler->get_slot($slotid);
        } else {
            $before = null;
            $slot = new slot($this->scheduler);
            $rules->require_can_add_slots();
        }

        $teacherid = $rules->resolve_slot_teacher($data->teacherid ?? 0, $slotid ? $slot : null);
        $bookinggroupid = (int) ($data->bookinggroupid ?? 0);
        if ($bookinggroupid) {
            $rules->require_schedulable_group($bookinggroupid);
        }

        $studentids = [];
        $newstudents = [];
        $removedids = [];
        for ($i = 0; $i < $data->appointment_repeats; $i++) {
            $studentids[$i] = self::posted_student($data->studentid[$i] ?? 0);
            $appointid = (int) ($data->appointid[$i] ?? 0);
            if ($appointid && !$slot->get_appointment($appointid)) {
                if ($DB->record_exists('scheduler_appointment', ['id' => $appointid])) {
                    throw new moodle_exception('invalidrecord', 'error', '', 'scheduler_appointment');
                }
                // Cancelled since the form was opened: nothing left to do for a row being removed.
                if (empty($data->deletestudent[$i])) {
                    throw new slot_changed_exception();
                }
            }
            if ($appointid && !empty($data->deletestudent[$i])) {
                $removedids[] = $appointid;
            }
            if (!$appointid && empty($data->deletestudent[$i]) && $studentids[$i] > 0) {
                $newstudents[] = $studentids[$i];
            }
        }
        $rules->require_schedulable_students($newstudents);
        // The form's rules again, for a caller that does not come through validation().
        if (!empty($data->exclusivityenable) && ($data->exclusivity ?? 0) <= 0) {
            throw new moodle_exception('exclusivitypositive', 'scheduler');
        }
        $this->require_places($slot, $newstudents, $removedids, $data->exclusivityenable ? (int) $data->exclusivity : 0);

        // Set data fields from input form.
        $slot->starttime = $data->starttime;
        $slot->duration = $data->duration;
        $slot->exclusivity = $data->exclusivityenable ? $data->exclusivity : 0;
        $slot->teacherid = $teacherid;
        $slot->appointmentlocation = $data->appointmentlocation;
        $slot->visibility = $data->visibility;
        $slot->meetingurl = \mod_scheduler\local\meeting_url::clean((string) ($data->meetingurl ?? ''));
        $slot->hideuntil = $data->hideuntil;
        $slot->emaildate = $data->emaildate;
        $slot->timemodified = time();

        if (!$slotid) {
            $slot->save(); // Make sure that a new slot has a slot id before proceeding.
        }

        $editor = $data->notes_editor;
        $slot->notes = file_save_draft_area_files(
            $editor['itemid'],
            $context->id,
            'mod_scheduler',
            'slotnote',
            $slot->id,
            $this->noteoptions,
            $editor['text']
        );
        $slot->notesformat = $editor['format'];

        $currentapps = $slot->get_appointments();
        $removedappointments = [];
        for ($i = 0; $i < $data->appointment_repeats; $i++) {
            $appointid = (int) ($data->appointid[$i] ?? 0);
            if (!empty($data->deletestudent[$i])) {
                $app = $appointid ? $slot->get_appointment($appointid) : null;
                if ($app) {
                    $removedappointments[] = $app->get_data();
                    $slot->remove_appointment($app);
                }
            } else if ($studentids[$i] > 0) {
                $app = null;
                if ($appointid) {
                    $app = $slot->get_appointment($appointid);
                } else {
                    $app = $slot->create_appointment();
                    $app->studentid = $studentids[$i];
                    // Only a member books as part of the group: classes/local/booking.php lets the group's members
                    // cancel the booking, so a student outside the group must not carry its id.
                    $app->bookinggroupid = ($bookinggroupid && groups_is_member($bookinggroupid, $studentids[$i]))
                        ? $bookinggroupid : 0;
                    $app->timecreated = time();
                    $app->save();
                }

                $app->attended = isset($data->attended[$i]);

                if (isset($data->grade)) {
                    $selgrade = $data->grade[$i];
                    $app->grade = ($selgrade >= 0) ? $selgrade : null;
                }

                if ($this->scheduler->uses_appointmentnotes()) {
                    $editor = $data->appointmentnote_editor[$i];
                    $app->appointmentnote = file_save_draft_area_files(
                        $editor['itemid'],
                        $context->id,
                        'mod_scheduler',
                        'appointmentnote',
                        $app->id,
                        $this->noteoptions,
                        $editor['text']
                    );
                    $app->appointmentnoteformat = $editor['format'];
                }

                if ($this->scheduler->uses_teachernotes()) {
                    $editor = $data->teachernote_editor[$i];
                    $app->teachernote = file_save_draft_area_files(
                        $editor['itemid'],
                        $context->id,
                        'mod_scheduler',
                        'teachernote',
                        $app->id,
                        $this->noteoptions,
                        $editor['text']
                    );
                    $app->teachernoteformat = $editor['format'];
                }
            }
        }

        $slot->save();

        // Remove students for canceled appointments.
        foreach ($removedappointments as $appointment) {
            course_group_helper::remove_booked_students($slot, $appointment);
        }

        // Ensure all currently booked students belong to the course group.
        course_group_helper::add_booked_students($slot);

        $slot = $this->scheduler->get_slot($slot->id);
        if ($before && (int) $before->visibility !== (int) $slot->visibility) {
            // The group says who booked the slot: it is shown to the people the slot now shows its members to.
            course_group_helper::set_group_visibility(
                (int) $slot->coursegroupid,
                (int) $this->scheduler->courseid,
                course_group_helper::group_visibility((int) $slot->visibility)
            );
        }

        return [$slot, $before, $removedappointments];
    }
}

/**
 * "Add session" form
 *
 * @package    mod_scheduler
 * @copyright  2013 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_addsession_form extends scheduler_slotform_base {
    /**
     * Form definition
     */
    protected function definition() {

        global $DB;

        $mform = $this->_form;

        // Start and end of range.
        $mform->addElement('date_selector', 'rangestart', get_string('date', 'scheduler'));
        $mform->setDefault('rangestart', time());

        $mform->addElement(
            'date_selector',
            'rangeend',
            get_string('enddate', 'scheduler'),
            ['optional'  => true]
        );

        // Weekdays selection.
        $checkboxes = [];
        $weekdays = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'];
        foreach ($weekdays as $day) {
            $checkboxes[] = $mform->createElement('advcheckbox', $day, '', get_string($day, 'scheduler'));
            $mform->setDefault($day, true);
        }

        $checkboxes[] = $mform->createElement('advcheckbox', 'saturday', '', get_string('saturday', 'scheduler'));
        $checkboxes[] = $mform->createElement('advcheckbox', 'sunday', '', get_string('sunday', 'scheduler'));
        $mform->addGroup($checkboxes, 'weekdays', get_string('addondays', 'scheduler'), null, false);

        // Start and end time.
        $hours = [];
        $minutes = [];
        for ($i = 0; $i <= 23; $i++) {
            $hours[$i] = sprintf("%02d", $i);
        }

        for ($i = 0; $i < 60; $i += 5) {
            $minutes[$i] = sprintf("%02d", $i);
        }

        $timegroup = [];
        if (right_to_left()) {
            $timegroup[] = $mform->createElement('static', 'timefrom', '', get_string('timefrom', 'scheduler'));
            $timegroup[] = $mform->createElement('select', 'startminute', get_string('minute', 'form'), $minutes);
            $timegroup[] = $mform->createElement('select', 'starthour', get_string('hour', 'form'), $hours);
            $timegroup[] = $mform->createElement('static', 'timeto', '', get_string('timeto', 'scheduler'));
            $timegroup[] = $mform->createElement('select', 'endminute', get_string('minute', 'form'), $minutes);
            $timegroup[] = $mform->createElement('select', 'endhour', get_string('hour', 'form'), $hours);
        } else {
            $timegroup[] = $mform->createElement('static', 'timefrom', '', get_string('timefrom', 'scheduler'));
            $timegroup[] = $mform->createElement('select', 'starthour', get_string('hour', 'form'), $hours);
            $timegroup[] = $mform->createElement('select', 'startminute', get_string('minute', 'form'), $minutes);
            $timegroup[] = $mform->createElement('static', 'timeto', '', get_string('timeto', 'scheduler'));
            $timegroup[] = $mform->createElement('select', 'endhour', get_string('hour', 'form'), $hours);
            $timegroup[] = $mform->createElement('select', 'endminute', get_string('minute', 'form'), $minutes);
        }

        $mform->addGroup($timegroup, 'timerange', get_string('timerange', 'scheduler'), null, false);

        // Divide into slots?
        $mform->addElement('selectyesno', 'divide', get_string('divide', 'scheduler'));
        $mform->setDefault('divide', 1);

        // Duration of the slot.
        $this->add_duration_field('minutesperslot');
        $mform->disabledIf('duration', 'divide', 'eq', '0');

        // Break between slots.
        $this->add_minutes_field('break', 'break', 0, 'minutes');
        $mform->disabledIf('break', 'divide', 'eq', '0');

        // Force when overlap?
        $mform->addElement('selectyesno', 'forcewhenoverlap', get_string('forcewhenoverlap', 'scheduler'));
        $mform->addHelpButton('forcewhenoverlap', 'forcewhenoverlap', 'scheduler');

        // Common fields.
        $this->add_base_fields();

        // Display slot from date - relative.
        $hideuntilsel = [];
        $hideuntilsel[0] = get_string('now', 'scheduler');
        $hideuntilsel[DAYSECS] = get_string('onedaybefore', 'scheduler');
        for ($i = 2; $i < 7; $i++) {
            $hideuntilsel[DAYSECS * $i] = get_string('xdaysbefore', 'scheduler', $i);
        }

        $hideuntilsel[WEEKSECS] = get_string('oneweekbefore', 'scheduler');
        for ($i = 2; $i < 7; $i++) {
            $hideuntilsel[WEEKSECS * $i] = get_string('xweeksbefore', 'scheduler', $i);
        }

        $mform->addElement('select', 'hideuntilrel', get_string('displayfrom', 'scheduler'), $hideuntilsel);
        $mform->setDefault('hideuntilsel', 0);

        // Member visibility.
        $this->add_visibility_field();

        // E-mail reminder from.
        $remindersel = [];
        $remindersel[-1] = get_string('never', 'scheduler');
        $remindersel[0] = get_string('onthemorningofappointment', 'scheduler');
        $remindersel[DAYSECS] = get_string('onedaybefore', 'scheduler');
        for ($i = 2; $i < 7; $i++) {
            $remindersel[DAYSECS * $i] = get_string('xdaysbefore', 'scheduler', $i);
        }

        $remindersel[WEEKSECS] = get_string('oneweekbefore', 'scheduler');
        for ($i = 2; $i < 7; $i++) {
            $remindersel[WEEKSECS * $i] = get_string('xweeksbefore', 'scheduler', $i);
        }

        $mform->addElement('select', 'emaildaterel', get_string('emailreminder', 'scheduler'), $remindersel);
        $mform->setDefault('remindersel', -1);

        // Slot comments.
        $mform->addElement(
            'editor',
            'notes_editor',
            get_string('comments', 'scheduler'),
            ['rows' => 3, 'columns' => 60],
            $this->noteoptions
        );
        $mform->setType('notes', PARAM_RAW); // Must be PARAM_RAW for rich text editor content.

        $this->add_action_buttons();
    }

    /**
     * Form validation
     *
     * @param array $data array of ("fieldname"=>value) of submitted data
     * @param array $files array of uploaded files "element_name"=>tmp_file_path
     * @return array of "element_name"=>"error_description" if there are errors,
     *         or an empty array if everything is OK (true allowed for backwards compatibility too).
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        // Range is negative.
        $fordays = 0;
        if ($data['rangeend'] > 0) {
            $fordays = ($data['rangeend'] - $data['rangestart']) / DAYSECS;
            if ($fordays < 0) {
                $errors['rangeend'] = get_string('negativerange', 'scheduler');
            }
        }

        // Time range is not positive.
        $starttime = $data['starthour'] * 60 + $data['startminute'];
        $endtime = $data['endhour'] * 60 + $data['endminute'];
        if ($starttime >= $endtime) {
            $errors['timerange'] = get_string('negativetimerange', 'scheduler');
        }

        // First slot is in the past. The range starts at midnight of the chosen day, so today passes.
        if ($data['rangestart'] < time() - DAYSECS) {
            $errors['rangestart'] = get_string('startpast', 'scheduler');
        }

        // Break must be nonnegative.
        if ($data['break'] < 0) {
            $errors['breakgroup'] = get_string('breaknotnegative', 'scheduler');
        }

        // The session may not create more slots than one request is allowed.
        if (!isset($errors['rangeend']) && !isset($errors['timerange']) && !isset($errors['breakgroup'])) {
            $toomany = session_size::error_for($data);
            if ($toomany !== null) {
                $errors['rangeend'] = $toomany;
            }
        }

        // Exclusivity, when enabled, is at least one student, as in the slot form.
        if (!empty($data['exclusivityenable']) && ($data['exclusivity'] ?? 0) <= 0) {
            $errors['exclusivitygroup'] = get_string('exclusivitypositive', 'scheduler');
        }

        // Conflicts are checked slot by slot when the session is created, see scheduler_action_doaddsession().

        return $errors;
    }
}
