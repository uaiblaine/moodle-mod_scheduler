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

namespace mod_scheduler\local\teacher;

use mod_scheduler\model\scheduler;

/**
 * The label of a selected student in the slot form's student autocomplete ('valuehtmlcallback').
 *
 * The autocomplete renders a label for every posted value, offered or not, so a forged id would print the name of
 * any account. A label is given only to a student the current user may schedule in this scheduler
 * ({@see rules::is_schedulable_student()}, the rule the form's validation applies) or one already booked in the slot
 * being edited (an existing appointment is frozen and keeps its student even after they leave the course); any
 * other id gets no label. An object rather than a closure, because formslib clones repeated elements through
 * serialize().
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class student_label {
    /**
     * Constructor.
     *
     * @param int $schedulerid the scheduler whose slot form shows the label
     * @param int $slotid the slot being edited, 0 for a new one
     */
    public function __construct(
        /** @var int the scheduler whose slot form shows the label */
        private int $schedulerid,
        /** @var int the slot being edited, 0 for a new one */
        private int $slotid
    ) {
    }

    /**
     * The label of one selected value.
     *
     * @param mixed $value the posted user id
     * @return string|false the rendered label, or false when the id is no student of this form
     */
    public function __invoke($value) {
        global $DB, $OUTPUT;

        $userid = (int) $value;
        if ($userid <= 0) {
            return false;
        }
        $booked = $this->slotid > 0
            && $DB->record_exists('scheduler_appointment', ['slotid' => $this->slotid, 'studentid' => $userid]);
        if (!$booked) {
            $scheduler = scheduler::load_by_id($this->schedulerid);
            if (!rules::for_current_user($scheduler)->is_schedulable_student($userid)) {
                return false;
            }
        }

        $fields = 'id, deleted' . \core_user\fields::for_name()->get_sql()->selects;
        $user = \core_user::get_user($userid, $fields);
        if (!$user) {
            return false;
        }
        return $OUTPUT->render_from_template('mod_scheduler/studentid', ['fullname' => fullname($user)]);
    }
}
