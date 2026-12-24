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
 * Tests of what a restore accepts from a backup: meeting links, links in texts, slots of deleted teachers.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Restore hardening, entered through a duplication (a same-course backup and restore that copies slots).
 *
 * The restore classes are not autoloaded, so no coverage attribute can name them.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class backup_restore_hardening_test extends \advanced_testcase {
    /**
     * Load the backup and restore infrastructure.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;

        parent::setUpBeforeClass();

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        require_once($CFG->dirroot . '/course/lib.php');
    }

    /**
     * A course with a slot-copying scheduler and one slot per teacher.
     *
     * @param int $count Number of slots (and teachers) to create.
     * @return array [course, scheduler record, teachers, slot ids in start order]
     */
    private function make_scheduler(int $count): array {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $dg = $this->getDataGenerator();
        $course = $dg->create_course();
        $teachers = [];
        $times = [];
        for ($i = 0; $i < $count; $i++) {
            $teachers[$i] = $dg->create_user();
            $dg->enrol_user($teachers[$i]->id, $course->id, 'editingteacher');
            $times[$i] = time() + ($i + 1) * DAYSECS;
        }
        $rec = $dg->create_module('scheduler', ['course' => $course->id, 'copyslotsonduplicate' => 1], [
            'slottimes' => $times,
            'slotteachers' => array_map(fn($t) => $t->id, $teachers),
        ]);
        $slotids = array_map(
            'intval',
            array_keys($DB->get_records('scheduler_slots', ['schedulerid' => $rec->id], 'starttime ASC'))
        );

        return [$course, $rec, $teachers, $slotids];
    }

    /**
     * Duplicate the scheduler and return the new instance id and course module id.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $rec The scheduler record (with cmid).
     * @return array [instance id, cmid]
     */
    private function duplicate(\stdClass $course, \stdClass $rec): array {
        $newcm = \core_courseformat\formatactions::cm($course)->duplicate((int) $rec->cmid);
        return [(int) $newcm->instance, (int) $newcm->id];
    }

    /**
     * A meeting link the slot form would refuse is restored empty; a valid one is kept.
     */
    public function test_invalid_meeting_url_is_restored_empty(): void {
        global $DB;

        [$course, $rec, , $slotids] = $this->make_scheduler(3);
        $DB->set_field('scheduler_slots', 'meetingurl', 'https://meet.example.com/ok?room=1', ['id' => $slotids[0]]);
        $DB->set_field('scheduler_slots', 'meetingurl', 'javascript:alert(1)', ['id' => $slotids[1]]);
        $DB->set_field('scheduler_slots', 'meetingurl', 'ftp://files.example.com/x', ['id' => $slotids[2]]);

        [$newid] = $this->duplicate($course, $rec);

        $urls = array_values($DB->get_fieldset_select(
            'scheduler_slots',
            'meetingurl',
            'schedulerid = :id ORDER BY starttime',
            ['id' => $newid]
        ));
        $this->assertEquals(['https://meet.example.com/ok?room=1', '', ''], $urls);
    }

    /**
     * Links to the activity in the booking instructions and the slot notes are decoded on restore.
     */
    public function test_links_in_instructions_and_notes_are_decoded(): void {
        global $CFG, $DB;

        [$course, $rec, , $slotids] = $this->make_scheduler(1);
        $link = $CFG->wwwroot . '/mod/scheduler/view.php?id=' . $rec->cmid;
        $DB->set_field('scheduler', 'bookinginstructions', "<a href=\"{$link}\">here</a>", ['id' => $rec->id]);
        $DB->set_field('scheduler_slots', 'notes', "<a href=\"{$link}\">here</a>", ['id' => $slotids[0]]);

        [$newid, $newcmid] = $this->duplicate($course, $rec);

        $instructions = $DB->get_field('scheduler', 'bookinginstructions', ['id' => $newid]);
        $notes = $DB->get_field('scheduler_slots', 'notes', ['schedulerid' => $newid]);
        foreach ([$instructions, $notes] as $text) {
            $this->assertStringNotContainsString('$@SCHEDULERVIEWBYID', $text);
            $this->assertStringContainsString('/mod/scheduler/view.php?id=' . $newcmid, $text);
        }
    }

    /**
     * A copied slot whose teacher was deleted is left out; the duplication itself succeeds.
     */
    public function test_slot_of_deleted_teacher_is_skipped_on_duplicate(): void {
        global $DB;

        [$course, $rec, $teachers] = $this->make_scheduler(2);
        delete_user($teachers[1]);

        [$newid] = $this->duplicate($course, $rec);

        $copied = $DB->get_records('scheduler_slots', ['schedulerid' => $newid]);
        $this->assertCount(1, $copied);
        $this->assertEquals($teachers[0]->id, reset($copied)->teacherid);
    }

    /**
     * Back up a course with its users and restore it into another existing course.
     *
     * @param int $sourceid The course to back up.
     * @param int $targetid The course to restore into.
     */
    private function backup_and_restore_into(int $sourceid, int $targetid): void {
        global $CFG, $USER;

        $CFG->keeptempdirectoriesonbackup = 1;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $sourceid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value(true);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $rc = new \restore_controller(
            $backupid,
            $targetid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_EXISTING_ADDING
        );
        $rc->get_plan()->get_setting('users')->set_value(true);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
    }

    /**
     * A course with a scheduler whose one group slot has its generated course group, booked by a student.
     *
     * @return array [course, scheduler record, slot id, generated group]
     */
    private function make_scheduler_with_generated_group(): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');

        $this->resetAfterTest();
        $this->setAdminUser();
        $dg = $this->getDataGenerator();
        $course = $dg->create_course();
        $teacher = $dg->create_and_enrol($course, 'editingteacher');
        $student = $dg->create_and_enrol($course, 'student');
        $rec = $dg->create_module('scheduler', ['course' => $course->id, 'groupcreation' => 2], [
            'slottimes' => [time() + DAYSECS],
            'slotteachers' => [$teacher->id],
            'slotexclusivity' => [3],
            'slotstudents' => [[$student->id]],
        ]);
        $slotid = (int) $DB->get_field('scheduler_slots', 'id', ['schedulerid' => $rec->id], MUST_EXIST);
        $groupid = (int) scheduler_create_coursegroup($DB->get_record('scheduler_slots', ['id' => $slotid]));
        groups_add_member($groupid, $student->id);

        return [$course, $rec, $slotid, $DB->get_record('groups', ['id' => $groupid], '*', MUST_EXIST)];
    }

    /**
     * The restored slot of the only scheduler restored into a course.
     *
     * @param int $courseid
     * @return \mod_scheduler\model\slot
     */
    private function restored_slot(int $courseid): \mod_scheduler\model\slot {
        global $DB;

        $schedulerid = (int) $DB->get_field('scheduler', 'id', ['course' => $courseid], MUST_EXIST);
        $scheduler = \mod_scheduler\model\scheduler::load_by_id($schedulerid);
        $slotid = (int) $DB->get_field('scheduler_slots', 'id', ['schedulerid' => $schedulerid], MUST_EXIST);
        return $scheduler->get_slot($slotid);
    }

    /**
     * Restored into a course that has a group of the same name, the slot does not adopt that group: the group
     * and its member survive the slot's deletion.
     */
    public function test_restore_does_not_adopt_a_same_named_group(): void {
        global $DB;

        [$course, , , $group] = $this->make_scheduler_with_generated_group();
        $dg = $this->getDataGenerator();
        $target = $dg->create_course();
        $foreign = $dg->create_group(['courseid' => $target->id, 'name' => $group->name]);
        $member = $dg->create_and_enrol($target, 'student');
        $dg->create_group_member(['groupid' => $foreign->id, 'userid' => $member->id]);

        $this->backup_and_restore_into((int) $course->id, (int) $target->id);

        $slot = $this->restored_slot((int) $target->id);
        $this->assertNotEquals(
            (int) $foreign->id,
            (int) $DB->get_field('scheduler_slots', 'coursegroupid', ['id' => $slot->id])
        );

        $slot->delete();

        $this->assertTrue($DB->record_exists('groups', ['id' => $foreign->id]));
        $this->assertTrue(groups_is_member($foreign->id, $member->id));
    }

    /**
     * Control: restored into a course without such a group, the slot keeps its restored generated group, which
     * goes with the slot.
     */
    public function test_restored_generated_group_goes_with_its_slot(): void {
        global $DB;

        [$course] = $this->make_scheduler_with_generated_group();
        $target = $this->getDataGenerator()->create_course();

        $this->backup_and_restore_into((int) $course->id, (int) $target->id);

        $slot = $this->restored_slot((int) $target->id);
        $groupid = (int) $DB->get_field('scheduler_slots', 'coursegroupid', ['id' => $slot->id]);
        $this->assertGreaterThan(0, $groupid);
        $this->assertTrue(course_group_helper::is_generated_group($groupid, (int) $target->id));

        $slot->delete();

        $this->assertFalse($DB->record_exists('groups', ['id' => $groupid]));
    }

    /**
     * After a restore into a course, a classmate does not see who booked an anonymous slot: the group a backup made
     * before 2026122400 left open to the course is closed, and one already hidden is hidden from the first page on.
     *
     * @param int $slotvisibility SCHEDULER_VISIBILITY_* constant
     * @param int $backedup visibility of the slot's group in the backup
     * @param int $expected its visibility once restored
     * @param bool $seen whether a classmate sees the group
     * @param bool $numbered whether the group has the plugin's id number in the backup; upstream never writes it
     */
    #[DataProvider('restored_group_visibilities')]
    public function test_restored_group_of_an_anonymous_slot_is_not_shown_to_the_course(
        int $slotvisibility,
        int $backedup,
        int $expected,
        bool $seen,
        bool $numbered = true
    ): void {
        global $DB;

        [$course, , $slotid, $group] = $this->make_scheduler_with_generated_group();
        $DB->set_field('scheduler_slots', 'visibility', $slotvisibility, ['id' => $slotid]);
        $DB->set_field('groups', 'visibility', $backedup, ['id' => $group->id]);
        if (!$numbered) {
            $DB->set_field('groups', 'idnumber', '', ['id' => $group->id]);
        }
        $dg = $this->getDataGenerator();
        $target = $dg->create_course();
        $classmate = $dg->create_and_enrol($target, 'student');
        $teacher = $dg->create_and_enrol($target, 'editingteacher');
        // Core remembers per course whether any group is hidden: here none was before the restore.
        \core_group\visibility::update_hiddengroups_cache((int) $target->id);

        $this->backup_and_restore_into((int) $course->id, (int) $target->id);

        $slot = $this->restored_slot((int) $target->id);
        $groupid = (int) $DB->get_field('scheduler_slots', 'coursegroupid', ['id' => $slot->id]);
        $this->assertTrue(course_group_helper::is_generated_group($groupid, (int) $target->id));
        $this->assertSame($expected, (int) $DB->get_field('groups', 'visibility', ['id' => $groupid]));
        // The groups column of the participants page is read with the first call; the second asks core's memory above.
        $this->setUser($teacher);
        $this->assertArrayHasKey($groupid, groups_get_all_groups($target->id, 0, 0, 'g.*', true));
        $this->assertCount(1, groups_get_members($groupid));
        $this->setUser($classmate);
        $this->assertSame($seen, isset(groups_get_all_groups($target->id, 0, 0, 'g.*', true)[$groupid]));
        $this->assertCount($seen ? 1 : 0, groups_get_members($groupid));
    }

    /**
     * Visibility of a slot and of its group in the backup, and what the restore makes of them.
     *
     * @return array[]
     */
    public static function restored_group_visibilities(): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/scheduler/lib.php');

        return [
            'anonymous slot, group open to the course' => [
                SCHEDULER_VISIBILITY_ANONYMOUS, (int) GROUPS_VISIBILITY_ALL, (int) GROUPS_VISIBILITY_MEMBERS, false,
            ],
            'anonymous slot, group hidden' => [
                SCHEDULER_VISIBILITY_ANONYMOUS, (int) GROUPS_VISIBILITY_OWN, (int) GROUPS_VISIBILITY_OWN, false,
            ],
            'slot shown to its members, group open to the course' => [
                SCHEDULER_VISIBILITY_SLOT, (int) GROUPS_VISIBILITY_ALL, (int) GROUPS_VISIBILITY_ALL, true,
            ],
            'anonymous slot, group without id number' => [
                SCHEDULER_VISIBILITY_ANONYMOUS, (int) GROUPS_VISIBILITY_ALL, (int) GROUPS_VISIBILITY_MEMBERS, false, false,
            ],
            'slot shown to its members, group without id number' => [
                SCHEDULER_VISIBILITY_SLOT, (int) GROUPS_VISIBILITY_ALL, (int) GROUPS_VISIBILITY_ALL, true, false,
            ],
        ];
    }

    /**
     * A group without id number that the restore creates is the slot's only with the name the plugin gave it: one named
     * otherwise is left as core restored it.
     */
    public function test_restore_recognises_a_group_without_id_number_by_its_name(): void {
        global $DB;

        [$course, , $slotid, $group] = $this->make_scheduler_with_generated_group();
        $DB->set_field('scheduler_slots', 'visibility', SCHEDULER_VISIBILITY_ANONYMOUS, ['id' => $slotid]);
        $legacy = ['id' => $group->id, 'idnumber' => '', 'visibility' => GROUPS_VISIBILITY_ALL];
        $dg = $this->getDataGenerator();
        foreach (['Study group' => false, $group->name => true] as $name => $recognised) {
            $DB->update_record('groups', $legacy + ['name' => $name]);
            $target = $dg->create_course();

            $this->backup_and_restore_into((int) $course->id, (int) $target->id);

            $restored = $DB->get_record('groups', ['courseid' => $target->id], '*', MUST_EXIST);
            $named = $DB->get_field('scheduler_slots', 'coursegroupid', ['id' => $this->restored_slot((int) $target->id)->id]);
            $this->assertSame($recognised ? (int) $restored->id : 0, (int) $named, $name);
            $this->assertSame($recognised, course_group_helper::is_generated_group((int) $restored->id, (int) $target->id));
            $this->assertSame(
                (int) ($recognised ? GROUPS_VISIBILITY_MEMBERS : GROUPS_VISIBILITY_ALL),
                (int) $restored->visibility,
                $name
            );
        }
    }

    /**
     * Links to the activity in every note of an appointment are decoded when the course is restored with its users.
     */
    public function test_links_in_appointment_notes_are_decoded(): void {
        global $CFG, $DB;

        [$course, $rec, $slotid] = $this->make_scheduler_with_generated_group();
        $link = "<a href=\"{$CFG->wwwroot}/mod/scheduler/view.php?id={$rec->cmid}\">here</a>";
        $fields = ['appointmentnote', 'teachernote', 'studentnote'];
        foreach ($fields as $field) {
            $DB->set_field('scheduler_appointment', $field, $link, ['slotid' => $slotid]);
        }
        $target = $this->getDataGenerator()->create_course();

        $this->backup_and_restore_into((int) $course->id, (int) $target->id);

        $slot = $this->restored_slot((int) $target->id);
        $newcmid = (int) $slot->get_scheduler()->get_cmid();
        $restored = $DB->get_record('scheduler_appointment', ['slotid' => $slot->id], '*', MUST_EXIST);
        foreach ($fields as $field) {
            $this->assertStringNotContainsString('$@SCHEDULERVIEWBYID', $restored->$field, $field);
            $this->assertStringContainsString('/mod/scheduler/view.php?id=' . $newcmid, $restored->$field, $field);
        }
    }
}
