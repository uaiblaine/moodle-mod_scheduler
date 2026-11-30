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
 * Appointment booking form of the scheduler module (using Moodle formslib)
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_scheduler\model\slot;
use mod_scheduler\model\appointment;

require_once($CFG->libdir . '/formslib.php');

/**
 * Student-side form to book or edit an appointment in a selected slot
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_booking_form extends moodleform
{
    /** @var slot the slot being booked */
    protected $slot;
    /** @var appointment|null the appointment set by prepare_booking_data() */
    protected $appointment = null;
    /** @var array filemanager options of the student file upload, set in definition() */
    protected $uploadoptions;
    /** @var array editor options of the student note, set in definition() */
    protected $noteoptions = [];
    /** @var bool whether an existing booking is being edited */
    protected $existing;

    /**
     * Create the booking form for a slot.
     *
     * @param slot $slot
     * @param mixed $action the action attribute for the form
     * @param bool $existing true to edit an existing booking: no captcha, and the default submit label
     */
    public function __construct(slot $slot, $action, $existing = false) {
        $this->slot = $slot;
        $this->existing = $existing;
        parent::__construct($action, null);
    }

    /**
     * Form definition
     */
    protected function definition() {

        global $CFG, $output;

        $mform = $this->_form;
        $scheduler = $this->slot->get_scheduler();

        $this->noteoptions = ['trusttext' => false, 'maxfiles' => 0, 'maxbytes' => 0,
                                   'context' => $scheduler->get_context(),
                                   'collapsed' => true, ];

        $this->uploadoptions = ['subdirs' => 0,
                                     'maxbytes' => $scheduler->uploadmaxsize,
                                     'maxfiles' => $scheduler->uploadmaxfiles, ];

        // Text field for student-supplied data.
        if ($scheduler->uses_studentnotes()) {
            $mform->addElement(
                'editor',
                'studentnote_editor',
                get_string('yourstudentnote', 'scheduler'),
                ['rows' => 3, 'columns' => 60],
                $this->noteoptions
            );
            $mform->setType('studentnote', PARAM_RAW); // Must be PARAM_RAW for rich text editor content.
            // Value 2 is the "Yes, student must enter a message" option of the activity settings.
            if ($scheduler->usestudentnotes == 2) {
                $mform->addRule('studentnote_editor', get_string('notesrequired', 'scheduler'), 'required');
            }
        }

        // Student file upload.
        if ($scheduler->uses_studentfiles()) {
            $mform->addElement(
                'filemanager',
                'studentfiles',
                get_string('uploadstudentfiles', 'scheduler'),
                null,
                $this->uploadoptions
            );
            if ($scheduler->requireupload) {
                $mform->addRule('studentfiles', get_string('uploadrequired', 'scheduler'), 'required');
            }
        }

        // Captcha.
        if ($scheduler->uses_bookingcaptcha() && !$this->existing) {
            $mform->addElement('recaptcha', 'bookingcaptcha', get_string('security_question', 'auth'), ['https' => true]);
            $mform->addHelpButton('bookingcaptcha', 'recaptcha', 'auth');
            $mform->closeHeaderBefore('bookingcaptcha');
        }

        $submitlabel = $this->existing ? null : get_string('confirmbooking', 'scheduler');
        $this->add_action_buttons(true, $submitlabel);
    }

    /**
     * Form validation
     *
     * @param array $data array of ("fieldname"=>value) of submitted data
     * @param array $files array of uploaded files "element_name"=>tmp_file_path
     * @return array of "element_name"=>"error_description" if there are errors,
     *         or an empty array if everything is OK.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        if (!$this->existing && $this->slot->get_scheduler()->uses_bookingcaptcha()) {
            $recaptcha = $this->_form->getElement('bookingcaptcha');
            if (!empty($this->_form->_submitValues['g-recaptcha-response'])) {
                $response = $this->_form->_submitValues['g-recaptcha-response'];
                if (true !== ($result = $recaptcha->verify($response))) {
                    $errors['bookingcaptcha'] = $result;
                }
            } else {
                $errors['bookingcaptcha'] = get_string('missingrecaptchachallengefield');
            }
        }

        return $errors;
    }

    /**
     * Build the form data of an appointment: the student note editor and a draft area holding its student files.
     *
     * @param appointment $appointment
     * @return stdClass
     */
    public function prepare_booking_data(appointment $appointment) {
        $this->appointment = $appointment;

        $newdata = clone($appointment->get_data());
        $context = $appointment->get_scheduler()->get_context();

        $newdata = file_prepare_standard_editor($newdata, 'studentnote', $this->noteoptions, $context);

        $draftitemid = file_get_submitted_draft_itemid('studentfiles');
        file_prepare_draft_area($draftitemid, $context->id, 'mod_scheduler', 'studentfiles', $appointment->id);
        $newdata->studentfiles = $draftitemid;

        return $newdata;
    }

    /**
     * Store the submitted student note and files in the appointment and save it.
     *
     * @param stdClass $formdata
     * @param appointment $appointment
     */
    public function save_booking_data(stdClass $formdata, appointment $appointment) {
        $scheduler = $appointment->get_scheduler();
        if ($scheduler->uses_studentnotes() && isset($formdata->studentnote_editor)) {
            $editor = $formdata->studentnote_editor;
            $appointment->studentnote = $editor['text'];
            $appointment->studentnoteformat = $editor['format'];
        }

        if ($scheduler->uses_studentfiles()) {
            file_save_draft_area_files(
                $formdata->studentfiles,
                $scheduler->context->id,
                'mod_scheduler',
                'studentfiles',
                $appointment->id,
                $this->uploadoptions
            );
        }

        $appointment->save();
    }
}
