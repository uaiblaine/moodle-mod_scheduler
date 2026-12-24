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
 * Scheduled background task for sending automated appointment reminders
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler\task;

defined('MOODLE_INTERNAL') || die();

require_once(dirname(__FILE__) . '/../../mailtemplatelib.php');

/**
 * Scheduled background task for sending automated appointment reminders
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class send_reminders extends \core\task\scheduled_task
{
    /**
     * Return the task's name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('sendreminders', 'mod_scheduler');
    }

    /**
     * Send the reminders that are due for slots that have not started yet, once per slot.
     *
     * A course or activity that is hidden or being deleted is skipped, and its reminders stay due; a student the
     * activity's restrictions keep out gets none. Each slot is marked as sent before its messages go out, by writing
     * only its reminder date, so a concurrent edit of the slot is kept, and a reminder is sent at most once.
     * A slot or a student that fails is reported and the run goes on with the next one.
     */
    public function execute() {

        global $DB;

        $date = make_timestamp(date('Y'), date('m'), date('d'), date('H'), date('i'));

        // Find relevant slots in all schedulers that students can open. An activity available but not shown on the course
        // page is one of them (cm.visibleoncoursepage). Decided here, before a slot is marked as sent.
        $sql = "SELECT s.id, s.schedulerid, s.teacherid
                  FROM {scheduler_slots} s
                  JOIN {course_modules} cm ON cm.instance = s.schedulerid AND cm.module = :moduleid
                  JOIN {course} c ON c.id = cm.course
                 WHERE s.emaildate > 0 AND s.emaildate <= :emaildate AND s.starttime > :starttime
                       AND cm.deletioninprogress = 0
                       AND cm.visible = 1
                       AND COALESCE(c.deletioninprogress, 0) = 0
                       AND c.visible = 1
              ORDER BY s.starttime, s.id";
        $params = [
            'moduleid' => $DB->get_field('modules', 'id', ['name' => 'scheduler'], MUST_EXIST),
            'emaildate' => $date,
            'starttime' => $date,
        ];
        $slots = $DB->get_records_sql($sql, $params);

        foreach ($slots as $slot) {
            try {
                // Mark as sent first, so that a failure does not send the reminder again on the next run.
                $DB->set_field('scheduler_slots', 'emaildate', -1, ['id' => $slot->id]);

                $teacher = $DB->get_record('user', ['id' => $slot->teacherid], '*', MUST_EXIST);
                $scheduler = \mod_scheduler\model\scheduler::load_by_id($slot->schedulerid);
                $slotm = $scheduler->get_slot($slot->id);
                $course = $scheduler->get_courserec();
                $context = $scheduler->get_context();
                $appointments = $slotm->get_appointments();
                $students = [];
                foreach ($appointments as $appointment) {
                    $students[(int) $appointment->studentid] = (object) ['id' => (int) $appointment->studentid];
                }
                $info = new \core_availability\info_module(get_fast_modinfo($course)->get_cm($scheduler->cmid));
                $admitted = $info->filter_user_list($students);

                // Send reminder to all students in the slot; one that fails does not keep it from the others.
                foreach ($appointments as $appointment) {
                    if (!array_key_exists((int) $appointment->studentid, $admitted)) {
                        continue;
                    }
                    try {
                        $student = \core_user::get_user($appointment->studentid, '*', MUST_EXIST);
                        // A student whose enrolment is suspended or has ended no longer takes part in the course.
                        if (!is_enrolled($context, $student, '', true)) {
                            continue;
                        }
                        \core\cron::setup_user($student, $course);
                        \scheduler_messenger::send_slot_notification(
                            $slotm,
                            'reminder',
                            'reminder',
                            $teacher,
                            $student,
                            $teacher,
                            $student,
                            $course
                        );
                    } catch (\Throwable $e) {
                        mtrace('Scheduler reminder for slot ' . $slot->id . ', student ' . $appointment->studentid
                            . ' failed: ' . $e->getMessage());
                    }
                }
            } catch (\Throwable $e) {
                mtrace('Scheduler reminder for slot ' . $slot->id . ' failed: ' . $e->getMessage());
            } finally {
                \core\cron::setup_user();
            }
        }
    }
}
