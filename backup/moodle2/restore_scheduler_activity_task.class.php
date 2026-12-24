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
 * Restore task for Scheduler.
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/scheduler/backup/moodle2/restore_scheduler_stepslib.php');

/**
 * Scheduler restore task that provides all the settings and steps to perform one complete restore of the activity.
 *
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_scheduler_activity_task extends restore_activity_task
{
    /** @var bool Whether the restored gradebook counts a grade the restore of the appointments cleared. */
    protected $gradebookoutdated = false;

    /**
     * Have the gradebook of the activity computed again once core has restored it.
     */
    public function recompute_gradebook(): void {
        $this->gradebookoutdated = true;
    }

    /**
     * Define (add) particular settings this activity can have
     */
    protected function define_my_settings() {
        // No particular settings for this activity.
    }

    /**
     * Define (add) particular steps this activity can have
     */
    protected function define_my_steps() {
        // Scheduler has only one structure step.
        $this->add_step(new restore_scheduler_activity_structure_step('scheduler_structure', 'scheduler.xml'));
    }

    /**
     * Once core has restored the calendar events, the groups and the gradebook, correct those of the slots.
     *
     * Core gives an event back with the type it had, which names the slot of the backup, and takes the events of several
     * students in one slot for the same event, restoring only the first.
     *
     * Core gives a group back with the visibility it had, and a backup made before 2026122400 has the groups of anonymous
     * slots open to the whole course. It does not count the hidden groups of the course again either: while it remembers
     * that there are none, it shows the members of every group.
     *
     * Core gives the gradebook back as it was in the backup, with the means that counted a -1 the restore has cleared.
     */
    public function after_restore() {
        global $CFG;

        if ($this->get_activityid()) {
            $scheduler = \mod_scheduler\model\scheduler::load_by_id($this->get_activityid());
            $scheduler->rebuild_calendar();

            // The visibility constants and the grade functions.
            require_once($CFG->dirroot . '/mod/scheduler/lib.php');
            if ($this->gradebookoutdated) {
                scheduler_update_grades($scheduler->get_data());
            }
            \mod_scheduler\local\repair::close_anonymous_groups((int) $this->get_activityid(), (int) $this->get_courseid());
            \core_group\visibility::update_hiddengroups_cache((int) $this->get_courseid());
        }
    }

    /**
     * Define the contents in the activity that must be
     * processed by the link decoder
     *
     * @return restore_decode_content[]
     */
    public static function define_decode_contents() {
        $contents = [];

        $contents[] = new restore_decode_content('scheduler', ['intro', 'bookinginstructions'], 'scheduler');
        $contents[] = new restore_decode_content('scheduler_slots', ['notes'], 'scheduler_slot');
        $contents[] = new restore_decode_content(
            'scheduler_appointment',
            ['appointmentnote', 'teachernote', 'studentnote'],
            'scheduler_appointment'
        );

        return $contents;
    }

    /**
     * Define the decoding rules for links belonging
     * to the activity to be executed by the link decoder
     *
     * {@see backup_scheduler_activity_task::encode_content_links()} writes these tokens.
     *
     * @return restore_decode_rule[]
     */
    public static function define_decode_rules() {
        $rules = [];

        $rules[] = new restore_decode_rule('SCHEDULERVIEWBYID', '/mod/scheduler/view.php?id=$1', 'course_module');
        $rules[] = new restore_decode_rule('SCHEDULERINDEX', '/mod/scheduler/index.php?id=$1', 'course');

        return $rules;
    }

    /**
     * Define the restore log rules that will be applied
     * by the {@see restore_logs_processor} when restoring
     * scheduler logs. It must return one array
     * of {@see restore_log_rule} objects
     *
     * @return restore_log_rule[]
     */
    public static function define_restore_log_rules() {
        $rules = [];

        $rules[] = new restore_log_rule('scheduler', 'add', 'view.php?id={course_module}', '{scheduler}');
        $rules[] = new restore_log_rule('scheduler', 'update', 'view.php?id={course_module}', '{scheduler}');
        $rules[] = new restore_log_rule('scheduler', 'view', 'view.php?id={course_module}', '{scheduler}');

        return $rules;
    }

    /**
     * Define the restore log rules that will be applied
     * by the {@see restore_logs_processor} when restoring
     * course logs. It must return one array
     * of {@see restore_log_rule} objects
     *
     * Note this rules are applied when restoring course logs
     * by the restore final task, but are defined here at
     * activity level. All them are rules not linked to any module instance (cmid = 0)
     *
     * @return restore_log_rule[]
     */
    public static function define_restore_log_rules_for_course() {
        $rules = [];

        $rules[] = new restore_log_rule('scheduler', 'view all', 'index.php?id={course}', null);

        return $rules;
    }
}
