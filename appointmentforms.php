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
 * Appointment-related forms of the scheduler module (using Moodle formslib)
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_scheduler\local\teacher\rules;
use mod_scheduler\model\appointment;
use mod_scheduler\permission\scheduler_permissions;

require_once($CFG->libdir . '/formslib.php');

/**
 * Teacher's form to edit one appointment: attendance, grade and notes.
 *
 * definition() reads the global $output, which view.php sets to the mod_scheduler renderer.
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_editappointment_form extends moodleform
{
    /**
     * @var appointment the appointment being edited
     */
    protected $appointment;

    /**
     * @var bool whether to offer copying the grade and notes to the slot's other appointments
     */
    protected $distribute;

    /**
     * @var scheduler_permissions permissions of the teacher
     */
    protected $permissions;

    /**
     * @var array options for notes fields
     */
    public $noteoptions;

    /**
     * Create a new edit appointment form
     *
     * @param appointment $appointment the appointment to edit
     * @param mixed $action the action attribute for the form
     * @param scheduler_permissions $permissions
     * @param bool $distribute whether to offer the "Distribute to the whole group" checkbox, which copies the grade and
     *        notes to the slot's other appointments
     *        ({@see \mod_scheduler\local\teacher\rules::distribute_appointment_data()})
     */
    public function __construct(appointment $appointment, $action, scheduler_permissions $permissions, $distribute) {
        $this->appointment = $appointment;
        $this->distribute = $distribute;
        $this->permissions = $permissions;
        $this->noteoptions = ['trusttext' => false, 'maxfiles' => -1, 'maxbytes' => 0,
                                   'context' => $permissions->get_context(),
                                   'subdirs' => false, 'collapsed' => true, ];
        parent::__construct($action, null);
    }

    /**
     * Form definition
     */
    protected function definition() {

        global $output, $USER;

        $mform = $this->_form;
        $scheduler = $this->appointment->get_scheduler();

        $candistribute = false;

        // Seen tickbox.
        $mform->addElement('checkbox', 'attended', get_string('attended', 'scheduler'));
        if (!$this->permissions->can_edit_attended($this->appointment)) {
            $mform->freeze('attended');
        }

        // Grade.
        if ($scheduler->uses_grades()) {
            if ($this->permissions->can_edit_grade($this->appointment)) {
                $gradechoices = $output->grading_choices($scheduler);
                $mform->addElement('select', 'grade', get_string('grade', 'scheduler'), $gradechoices);
                $candistribute = true;
            } else if ($scheduler->can_view_grade_of((int) $this->appointment->studentid, (int) $USER->id)) {
                $gradetext = $output->format_grade($scheduler, $this->appointment->grade);
                $mform->addElement('static', 'gradedisplay', get_string('grade', 'scheduler'), $gradetext);
            }
        }

        // Appointment notes (visible to teacher and/or student).
        if ($scheduler->uses_appointmentnotes()) {
            if ($this->permissions->can_edit_notes($this->appointment)) {
                $mform->addElement(
                    'editor',
                    'appointmentnote_editor',
                    get_string('appointmentnote', 'scheduler'),
                    ['rows' => 3, 'columns' => 60],
                    $this->noteoptions
                );
                $mform->setType('appointmentnote', PARAM_RAW); // Must be PARAM_RAW for rich text editor content.
                $candistribute = true;
            } else {
                $note = $output->format_notes(
                    $this->appointment->appointmentnote,
                    $this->appointment->appointmentnoteformat,
                    $scheduler->get_context(),
                    'appointmentnote',
                    $this->appointment->id
                );
                $mform->addElement('static', 'appointmentnote_display', get_string('appointmentnote', 'scheduler'), $note);
            }
        }

        if ($scheduler->uses_teachernotes()) {
            if ($this->permissions->can_edit_notes($this->appointment)) {
                $mform->addElement(
                    'editor',
                    'teachernote_editor',
                    get_string('teachernote', 'scheduler'),
                    ['rows' => 3, 'columns' => 60],
                    $this->noteoptions
                );
                $mform->setType('teachernote', PARAM_RAW); // Must be PARAM_RAW for rich text editor content.
                $candistribute = true;
            } else if ($this->permissions->teacher_can_see_slot($this->appointment->get_slot())) {
                // The confidential note is shown read-only to teachers only, never to the appointment's own student.
                $note = $output->format_notes(
                    $this->appointment->teachernote,
                    $this->appointment->teachernoteformat,
                    $scheduler->get_context(),
                    'teachernote',
                    $this->appointment->id
                );
                $mform->addElement('static', 'teachernote_display', get_string('teachernote', 'scheduler'), $note);
            }
        }

        if ($this->distribute && $candistribute) {
            $mform->addElement('checkbox', 'distribute', get_string('distributetoslot', 'scheduler'));
            $mform->setDefault('distribute', false);
        }

        $this->add_action_buttons();
    }

    /**
     * Form validation.
     *
     * @param array $data array of ("fieldname"=>value) of submitted data
     * @param array $files array of uploaded files "element_name"=>tmp_file_path
     * @return array of "element_name"=>"error_description" if there are errors,
     *         or an empty array if everything is OK.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        return $errors;
    }

    /**
     * Prepare form data from an appointment record
     *
     * A note's files are copied into a draft area of the current user only where definition() gives them its editor:
     * a reader who may not edit the notes gets no copy of the files, the confidential teacher note's among them.
     *
     * @param appointment $appointment appointment to edit
     * @return stdClass form data
     */
    public function prepare_appointment_data(appointment $appointment) {
        $newdata = clone($appointment->get_data());
        $scheduler = $this->appointment->get_scheduler();
        $context = $scheduler->get_context();
        $caneditnotes = $this->permissions->can_edit_notes($this->appointment);

        if ($scheduler->uses_appointmentnotes() && $caneditnotes) {
            $newdata = file_prepare_standard_editor(
                $newdata,
                'appointmentnote',
                $this->noteoptions,
                $context,
                'mod_scheduler',
                'appointmentnote',
                $this->appointment->id
            );
        }

        if ($scheduler->uses_teachernotes() && $caneditnotes) {
            $newdata = file_prepare_standard_editor(
                $newdata,
                'teachernote',
                $this->noteoptions,
                $context,
                'mod_scheduler',
                'teachernote',
                $this->appointment->id
            );
        }
        return $newdata;
    }

    /**
     * Save form data into appointment record
     *
     * Each field is written only when the user may edit it on this appointment, whatever the form data carries:
     * a frozen or static field never reaches the record. "Distribute" copies to the slot's other appointments only
     * the fields the user may edit there too. The appointment is read again under the booking lock, so what the student
     * or another teacher saved since the form was opened, in a field this form does not write, stays.
     *
     * @param stdClass $formdata data extracted from form
     * @param appointment $appointment appointment to update
     * @throws dml_missing_record_exception when the appointment was deleted meanwhile
     */
    public function save_appointment_data(stdClass $formdata, appointment $appointment) {
        // The attended flag and the distribution to other appointments are written under the booking lock.
        $scheduler = $appointment->get_scheduler();
        \mod_scheduler\local\booking::with_lock($scheduler, function () use ($formdata, $scheduler, $appointment) {
            [, $current] = $scheduler->get_slot_appointment($appointment->id);
            $this->save_appointment_data_locked($formdata, $current);
        });
    }

    /**
     * The writes of {@see save_appointment_data()}, run while the booking lock is held.
     *
     * @param stdClass $formdata data extracted from form
     * @param appointment $appointment appointment to update
     */
    private function save_appointment_data_locked(stdClass $formdata, appointment $appointment) {
        global $USER;

        $scheduler = $appointment->get_scheduler();
        $cid = $scheduler->context->id;
        $permissions = $this->permissions;

        if ($permissions->can_edit_attended($appointment)) {
            $appointment->attended = isset($formdata->attended);
        }

        if ($scheduler->uses_grades() && isset($formdata->grade) && $permissions->can_edit_grade($appointment)) {
            // The "No grade" option of the select posts -1.
            $appointment->grade = ($formdata->grade >= 0) ? $formdata->grade : null;
        }

        $caneditnotes = $permissions->can_edit_notes($appointment);
        if ($caneditnotes && $scheduler->uses_appointmentnotes() && isset($formdata->appointmentnote_editor)) {
            $editor = $formdata->appointmentnote_editor;
            $appointment->appointmentnote = file_save_draft_area_files(
                $editor['itemid'],
                $cid,
                'mod_scheduler',
                'appointmentnote',
                $appointment->id,
                $this->noteoptions,
                $editor['text']
            );
            $appointment->appointmentnoteformat = $editor['format'];
        }

        if ($caneditnotes && $scheduler->uses_teachernotes() && isset($formdata->teachernote_editor)) {
            $editor = $formdata->teachernote_editor;
            $appointment->teachernote = file_save_draft_area_files(
                $editor['itemid'],
                $cid,
                'mod_scheduler',
                'teachernote',
                $appointment->id,
                $this->noteoptions,
                $editor['text']
            );
            $appointment->teachernoteformat = $editor['format'];
        }

        $appointment->save();
        if (!empty($formdata->distribute)) {
            $rules = new rules($scheduler, $permissions, (int) $USER->id);
            $rules->distribute_appointment_data($appointment);
        }
    }
}
