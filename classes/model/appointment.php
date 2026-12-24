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
 * A class for representing a scheduler appointment.
 *
 * @package    mod_scheduler
 * @copyright  2011 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler\model;

defined('MOODLE_INTERNAL') || die();

// Elements from lib.php needed for grade functionality.
require_once($CFG->dirroot . '/mod/scheduler/lib.php');

/**
 * A class for representing a scheduler appointment.
 *
 * @copyright  2011 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appointment extends mvc_child_record_model
{
    /**
     * @var array|null the fields as they are in the database, null for a record not read from it or saved to it yet
     */
    protected $stored = null;

    /**
     * get_table
     *
     * @return string
     */
    protected function get_table() {
        return 'scheduler_appointment';
    }

    /**
     * Create a new, unsaved individual appointment in a slot.
     *
     * @param slot $slot
     */
    public function __construct(slot $slot) {
        parent::__construct();
        $this->data = new \stdClass();
        $this->set_parent($slot);
        $this->data->slotid = $slot->get_id();
        $this->data->attended = 0;
        $this->data->appointmentnoteformat = FORMAT_HTML;
        $this->data->teachernoteformat = FORMAT_HTML;
        $this->data->bookinggroupid = 0;
    }

    /**
     * Load data from a database record
     *
     * @param \stdClass $rec the database record
     */
    public function load_record(\stdClass $rec) {
        parent::load_record($rec);
        $this->stored = $this->comparable_fields();
    }

    /**
     * Whether the appointment differs from its database record, or has none yet.
     *
     * @return bool
     */
    public function is_changed(): bool {
        return $this->stored === null || $this->stored !== $this->comparable_fields();
    }

    /**
     * The fields in the form the database returns them, so that 0 differs from null and '0' does not from 0.
     *
     * @return array
     */
    private function comparable_fields(): array {
        return array_map(
            fn($value) => $value === null ? null : (string) (is_bool($value) ? (int) $value : $value),
            (array) $this->data
        );
    }

    /**
     * Save the appointment and update the student's grade in the gradebook.
     */
    public function save() {
        $this->data->slotid = $this->get_parent()->get_id();
        parent::save();
        $this->stored = $this->comparable_fields();
        $scheddata = $this->get_scheduler()->get_data();
        scheduler_update_grades($scheddata, $this->studentid);
    }

    /**
     * Delete the appointment with everything it left elsewhere, whichever path deletes it.
     *
     * Deletes its files, updates the student's grade in the gradebook (unless the whole activity goes, grade item
     * included), removes the student's calendar event and their name from the teacher's event, and takes the student
     * out of the slot's generated course group.
     */
    public function delete() {
        $studid = (int) $this->studentid;
        $appid = (int) $this->get_id();
        $bookinggroupid = (int) ($this->data->bookinggroupid ?? 0);
        $slot = $this->get_slot();
        parent::delete();

        if (!$this->get_scheduler()->is_being_deleted()) {
            $scheddata = $this->get_scheduler()->get_data();
            scheduler_update_grades($scheddata, $studid);
        }

        if ($appid) {
            \mod_scheduler\local\appointment_files::delete_for_appointment($this->get_scheduler()->get_context()->id, $appid);
        }

        $slot->remove_student_from_calendar($studid);
        \mod_scheduler\course_group_helper::remove_booked_students(
            $slot,
            (object) ['studentid' => $studid, 'bookinggroupid' => $bookinggroupid]
        );
    }

    /**
     * Retrieve the slot associated with this appointment
     *
     * @return slot
     */
    public function get_slot() {
        return $this->get_parent();
    }

    /**
     * Retrieve the scheduler associated with this appointment
     *
     * @return scheduler
     */
    public function get_scheduler() {
        return $this->get_parent()->get_parent();
    }

    /**
     * Return the student's user record.
     *
     * @return \stdClass|null null if no student is assigned to this appointment, which should never happen
     */
    public function get_student() {
        global $DB;
        if ($this->data->studentid) {
            return $DB->get_record('user', ['id' => $this->data->studentid], '*', MUST_EXIST);
        } else {
            return null;
        }
    }

    /**
     * Has this student attended?
     *
     * @return bool
     */
    public function is_attended() {
        return (bool) $this->data->attended;
    }

    /**
     * Are there any student notes associated with this appointment?
     * @return boolean
     */
    public function has_studentnotes() {
        return $this->get_scheduler()->uses_studentnotes() && !empty($this->studentnote) &&
                strlen(trim(strip_tags($this->studentnote))) > 0;
    }

    /**
     * How many files has the student uploaded for this appointment?
     *
     * @return int
     */
    public function count_studentfiles() {
        if (!$this->get_scheduler()->uses_studentfiles()) {
            return 0;
        }

        $ctx = $this->get_scheduler()->context->id;
        $fs = get_file_storage();
        $files = $fs->get_area_files($ctx, 'mod_scheduler', 'studentfiles', $this->id, "filename", false);
        return count($files);
    }
}
