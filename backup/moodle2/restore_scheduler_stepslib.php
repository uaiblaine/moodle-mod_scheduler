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
 * Define all the restore steps that will be used by the restore_scheduler_activity_task
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Structure step to restore one scheduler activity
 *
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_scheduler_activity_structure_step extends restore_activity_structure_step
{
    /** @var bool Whether this is a duplication within the same course. */
    protected $isduplicate = false;

    /** @var bool Whether slots are restored without user data: a duplicate with "copyslotsonduplicate" on. */
    protected $copyslots = false;

    /**
     * Define the paths to restore; slots also without user data when the activity is duplicated in its course.
     *
     * @return array
     */
    protected function define_structure() {
        global $DB;

        $userinfo = $this->get_setting_value('userinfo');
        $task = $this->get_task();

        $restoreinfo = $DB->get_record(
            'backup_controllers',
            ['backupid' => $task->get_restoreid()],
            'type, purpose, interactive',
            MUST_EXIST
        );

        $this->isduplicate =
                $restoreinfo->type === backup::TYPE_1ACTIVITY
                && (int) $restoreinfo->purpose === backup::MODE_IMPORT
                && (bool) $restoreinfo->interactive === backup::INTERACTIVE_NO
                && $task->is_samesite()
                && (int) $task->get_old_courseid() === (int) $this->get_courseid();

        $paths = [new restore_path_element('scheduler', '/activity/scheduler')];
        if ($userinfo || $this->isduplicate) {
            $paths[] = new restore_path_element('scheduler_slot', '/activity/scheduler/slots/slot');
        }

        if ($userinfo) {
            $paths[] = new restore_path_element(
                'scheduler_appointment',
                '/activity/scheduler/slots/slot/appointments/appointment'
            );
        }

        return $this->prepare_activity_structure($paths);
    }

    /**
     * Restore the scheduler record and decide whether a duplicate copies its slots.
     *
     * @param array $data
     */
    protected function process_scheduler($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->course = $this->get_courseid();

        $data->bookingstart = $this->apply_date_offset($data->bookingstart ?? 0);
        $data->bookingend = $this->apply_date_offset($data->bookingend ?? 0);
        $data->timemodified = $this->apply_date_offset($data->timemodified);

        if ($data->scale < 0) {
            // Scale found, get mapping.
            $data->scale = -($this->get_mappingid('scale', abs($data->scale)));
        }

        if (is_null($data->gradingstrategy)) {
            // Catch inconsistent data created by pre-1.9 DB schema.
            $data->gradingstrategy = 0;
        }

        if (!isset($data->bookingtype)) {
            $data->bookingtype = get_config('mod_scheduler', 'mixindivgroup') ? 1 : 2;
        }

        if ($data->bookingrouping > 0) {
            if ($this->isduplicate) {
                // A duplicate stays in its course and keeps the grouping id, when it still exists there.
                $grouping = ['id' => $data->bookingrouping, 'courseid' => $this->get_courseid()];
                $newgrouping = $DB->get_field('groupings', 'id', $grouping);
            } else {
                $newgrouping = $this->get_mappingid('grouping', $data->bookingrouping);
            }
            if (!$newgrouping) {
                // No grouping to bind the group bookings to: 0 would open them to every group of the course.
                $this->log('scheduler: booking grouping not found, group booking turned off', backup::LOG_WARNING);
            }
            $data->bookingrouping = $newgrouping ?: -1;
        }

        $data->groupcreation = (int) ($data->groupcreation ?? 0);
        $data->copyslotsonduplicate = (int) ($data->copyslotsonduplicate ?? 0);
        $this->copyslots = $this->isduplicate && !empty($data->copyslotsonduplicate);

        // Insert the scheduler record.
        $newitemid = $DB->insert_record('scheduler', $data);
        // Immediately after inserting "activity" record, call this.
        $this->apply_activity_instance($newitemid);
    }

    /**
     * Restore one slot, or skip it and its appointments when neither user data nor a slot-copying duplicate asks for it.
     *
     * @param array $data
     * @return int|null self::SKIP_ALL_CHILDREN when the slot is skipped
     */
    protected function process_scheduler_slot($data) {
        global $CFG, $DB;

        $userinfo = $this->get_setting_value('userinfo');
        if (!$userinfo && !$this->copyslots) {
            return self::SKIP_ALL_CHILDREN;
        }
        $data = (object)$data;
        $data->meetingurl = \mod_scheduler\local\meeting_url::clean((string) ($data->meetingurl ?? ''));
        $oldid = $data->id;

        $data->schedulerid = $this->get_new_parentid('scheduler');
        $data->starttime = $this->apply_date_offset($data->starttime);
        $data->timemodified = $this->apply_date_offset($data->timemodified);
        // The value -1 marks a reminder already sent; it is no date.
        $data->emaildate = $data->emaildate > 0 ? $this->apply_date_offset($data->emaildate) : $data->emaildate;
        $data->hideuntil = $this->apply_date_offset($data->hideuntil);
        if ($this->copyslots && !$userinfo) {
            // Same-site, same-course duplication preserves the teacher assignment; a slot whose teacher
            // has been deleted since is left out rather than failing the whole duplication.
            if (!$DB->record_exists('user', ['id' => $data->teacherid, 'deleted' => 0])) {
                return self::SKIP_ALL_CHILDREN;
            }

            $data->coursegroupid = 0;
        } else {
            $data->teacherid = $this->get_mappingid('user', $data->teacherid);

            $oldgroupid = (int) ($data->coursegroupid ?? 0);
            $data->coursegroupid = $oldgroupid
                    ? (int) $this->get_mappingid('group', $oldgroupid, 0)
                    : 0;

            // A backup of upstream, or made before 2026113001, has the generated groups without the plugin's id number.
            // Core records the context of the files only for a group it created: an existing one is never marked.
            $mapping = $data->coursegroupid ? $this->get_mapping('group', $oldgroupid) : false;
            if ($mapping && $mapping->parentitemid !== null) {
                \mod_scheduler\course_group_helper::mark_restored_legacy_group(
                    $data->coursegroupid,
                    (int) $this->get_courseid(),
                    (int) $oldid
                );
            }

            // Core maps a backed-up group onto an existing group of the same name in the target course; a group the
            // plugin did not generate is never the slot's group, so that nothing of the plugin changes or deletes it.
            if (!\mod_scheduler\course_group_helper::is_generated_group($data->coursegroupid, (int) $this->get_courseid())) {
                $data->coursegroupid = 0;
            }
        }

        $newitemid = $DB->insert_record('scheduler_slots', $data);
        $this->set_mapping('scheduler_slot', $oldid, $newitemid, true);

        // A copied group slot gets a course group of its own when groups are created with the slot (groupcreation 1).
        if ($this->copyslots && !$userinfo && (int) $data->exclusivity !== 1) {
            $groupcreation = (int) $DB->get_field(
                'scheduler',
                'groupcreation',
                ['id' => $data->schedulerid],
                MUST_EXIST
            );

            if ($groupcreation === 1) {
                require_once($CFG->dirroot . '/mod/scheduler/locallib.php');

                $copiedslot = (object) [
                    'id' => $newitemid,
                    'schedulerid' => $data->schedulerid,
                    'starttime' => $data->starttime,
                ];

                scheduler_create_coursegroup($copiedslot);
            }
        }
    }

    /**
     * Restore one appointment (user data only).
     *
     * @param array $data
     */
    protected function process_scheduler_appointment($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;

        $data->slotid = $this->get_new_parentid('scheduler_slot');

        $data->timecreated = $this->apply_date_offset($data->timecreated);
        $data->timemodified = $this->apply_date_offset($data->timemodified);

        $data->studentid = $this->get_mappingid('user', $data->studentid);

        // Backups made before 2026122400 may carry -1, the "No grade" option, as a grade.
        if (isset($data->grade) && $data->grade < 0) {
            $data->grade = null;
            $this->get_task()->recompute_gradebook();
        }

        // Backups made before group tracking lack this field: -1 marks the group as unknown, as the upgrade does.
        $bookinggroupid = (int) ($data->bookinggroupid ?? -1);
        if ($bookinggroupid > 0) {
            $data->bookinggroupid = $this->get_mappingid(
                'group',
                $bookinggroupid,
                0
            );
        } else {
            // Preserve individual bookings and bookings with an unknown group.
            $data->bookinggroupid = $bookinggroupid;
        }

        $newitemid = $DB->insert_record('scheduler_appointment', $data);
        $this->set_mapping('scheduler_appointment', $oldid, $newitemid, true);
    }

    /**
     * Restore the file areas once the records and their id mappings exist.
     */
    protected function after_execute() {
        // Add scheduler related files.
        $this->add_related_files('mod_scheduler', 'intro', null);
        $this->add_related_files('mod_scheduler', 'bookinginstructions', null);
        $this->add_related_files('mod_scheduler', 'slotnote', 'scheduler_slot');
        $this->add_related_files('mod_scheduler', 'appointmentnote', 'scheduler_appointment');
        $this->add_related_files('mod_scheduler', 'teachernote', 'scheduler_appointment');
        $this->add_related_files('mod_scheduler', 'studentfiles', 'scheduler_appointment');
    }
}
