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
 * Tests of what an appointment and a slot leave behind when they are deleted, and of the two tasks.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use core_privacy\local\request\approved_contextlist;
use mod_scheduler\local\appointment_files;
use mod_scheduler\model\appointment;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/scheduler/lib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Lifecycle tests: files, calendar events, generated course groups and grades follow every deletion path.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(appointment::class)]
#[CoversClass(slot::class)]
#[CoversClass(scheduler::class)]
#[CoversClass(appointment_files::class)]
#[CoversClass(course_group_helper::class)]
#[CoversClass(task\purge_unused_slots::class)]
#[CoversClass(task\send_reminders::class)]
#[CoversFunction('scheduler_create_coursegroup')]
#[CoversFunction('scheduler_update_grades')]
final class lifecycle_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var int */
    private $teacherid;
    /** @var int */
    private $student1;
    /** @var int */
    private $student2;

    /**
     * Create the course and its users.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // The tests read group memberships through core, which shows those of a slot's group to who may see the group.
        $this->setAdminUser();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacherid = (int) $gen->create_and_enrol($this->course, 'editingteacher')->id;
        $this->student1 = (int) $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Alpha', 'lastname' => 'One'])->id;
        $this->student2 = (int) $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Beta', 'lastname' => 'Two'])->id;
    }

    /**
     * Create an activity with one future slot of the teacher booked by both students.
     *
     * @param array $record activity fields
     * @param array $options generator options merged over the default slot
     * @return scheduler
     */
    private function create_scheduler(array $record = [], array $options = []): scheduler {
        $record['course'] = $this->course->id;
        $options += [
            'slottimes' => [time() + DAYSECS],
            'slotteachers' => [$this->teacherid],
            'slotexclusivity' => [3],
            'slotstudents' => [[$this->student1, $this->student2]],
        ];
        $instance = $this->getDataGenerator()->create_module('scheduler', $record, $options);
        return scheduler::load_by_id($instance->id);
    }

    /**
     * The first slot of an activity, loaded through the model.
     *
     * @param scheduler $scheduler
     * @return slot
     */
    private function first_slot(scheduler $scheduler): slot {
        $slots = $scheduler->get_all_slots();
        return reset($slots);
    }

    /**
     * Store a file.
     *
     * @param scheduler $scheduler
     * @param string $area
     * @param int $itemid
     */
    private function add_file(scheduler $scheduler, string $area, int $itemid): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $scheduler->get_context()->id,
            'component' => 'mod_scheduler',
            'filearea' => $area,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => 'f.txt',
        ], 'content');
    }

    /**
     * Number of files (not directories) in an area item.
     *
     * @param scheduler $scheduler
     * @param string $area
     * @param int $itemid
     * @return int
     */
    private function count_files(scheduler $scheduler, string $area, int $itemid): int {
        return count(get_file_storage()->get_area_files(
            $scheduler->get_context()->id,
            'mod_scheduler',
            $area,
            $itemid,
            'id',
            false
        ));
    }

    /**
     * Delete a student's data in an activity through the privacy provider.
     *
     * @param scheduler $scheduler
     * @param int $userid
     */
    private function privacy_delete(scheduler $scheduler, int $userid): void {
        $contextlist = new approved_contextlist(
            \core_user::get_user($userid),
            'mod_scheduler',
            [$scheduler->get_context()->id]
        );
        privacy\provider::delete_data_for_user($contextlist);
    }

    /**
     * Deleting an appointment deletes the student's uploads and leaves the other student's alone.
     */
    public function test_appointment_deletion_removes_student_uploads(): void {
        $scheduler = $this->create_scheduler(['usebookingform' => 1, 'uploadmaxfiles' => 2]);
        $slot = $this->first_slot($scheduler);
        $app1 = $slot->get_student_appointment($this->student1);
        $app2 = $slot->get_student_appointment($this->student2);
        $this->add_file($scheduler, 'studentfiles', (int) $app1->id);
        $this->add_file($scheduler, 'studentfiles', (int) $app2->id);
        $this->assertSame(1, $app1->count_studentfiles());

        $scheduler->delete_appointment($app1->id);

        $this->assertSame(0, $this->count_files($scheduler, 'studentfiles', (int) $app1->id));
        $this->assertSame(1, $this->count_files($scheduler, 'studentfiles', (int) $app2->id));
    }

    /**
     * The privacy deletion removes the student's uploads too.
     */
    public function test_privacy_deletion_removes_student_uploads(): void {
        $scheduler = $this->create_scheduler(['usebookingform' => 1, 'uploadmaxfiles' => 2]);
        $slot = $this->first_slot($scheduler);
        $app1 = (int) $slot->get_student_appointment($this->student1)->id;
        $app2 = (int) $slot->get_student_appointment($this->student2)->id;
        $this->add_file($scheduler, 'studentfiles', $app1);
        $this->add_file($scheduler, 'studentfiles', $app2);

        $this->privacy_delete($scheduler, $this->student1);

        $this->assertSame(0, $this->count_files($scheduler, 'studentfiles', $app1));
        $this->assertSame(1, $this->count_files($scheduler, 'studentfiles', $app2));
    }

    /**
     * Uploads are counted when uploads are on, whether or not student notes are.
     */
    public function test_count_studentfiles_follows_the_upload_setting(): void {
        $scheduler = $this->create_scheduler(['usebookingform' => 1, 'uploadmaxfiles' => 2, 'usestudentnotes' => 0]);
        $app1 = $this->first_slot($scheduler)->get_student_appointment($this->student1);
        $this->add_file($scheduler, 'studentfiles', (int) $app1->id);

        $this->assertSame(1, $app1->count_studentfiles());
    }

    /**
     * The upgrade cleanup deletes appointment files whose appointment is gone or belongs to another activity.
     */
    public function test_orphan_appointment_files_are_deleted(): void {
        global $DB;

        $scheduler = $this->create_scheduler();
        $other = $this->create_scheduler();
        $app1 = (int) $this->first_slot($scheduler)->get_student_appointment($this->student1)->id;
        $foreignapp = (int) $this->first_slot($other)->get_student_appointment($this->student1)->id;
        $missing = (int) $DB->get_field_sql('SELECT MAX(id) FROM {scheduler_appointment}') + 100;

        foreach (appointment_files::AREAS as $area) {
            $this->add_file($scheduler, $area, $app1);
            $this->add_file($scheduler, $area, $missing);
            $this->add_file($scheduler, $area, $foreignapp);
        }
        $this->add_file($scheduler, 'slotnote', $missing);

        $ticks = 0;
        $deleted = appointment_files::delete_orphans(function () use (&$ticks) {
            $ticks++;
        });

        $this->assertSame(2 * count(appointment_files::AREAS), $deleted);
        $this->assertSame($deleted, $ticks, 'The upgrade can extend its time limit once per deletion');
        foreach (appointment_files::AREAS as $area) {
            $this->assertSame(1, $this->count_files($scheduler, $area, $app1), $area);
            $this->assertSame(0, $this->count_files($scheduler, $area, $missing), $area);
            $this->assertSame(0, $this->count_files($scheduler, $area, $foreignapp), $area);
        }
        $this->assertSame(1, $this->count_files($scheduler, 'slotnote', $missing));
    }

    /**
     * The privacy deletion removes the student's calendar event and their name from the teacher's event.
     */
    public function test_privacy_deletion_removes_the_students_calendar_entries(): void {
        global $DB;

        $scheduler = $this->create_scheduler();
        $slot = $this->first_slot($scheduler);
        $slot->save();
        $studenttype = 'SSstu:' . $slot->id;
        $teachertype = 'SSsup:' . $slot->id;
        $this->assertTrue($DB->record_exists('event', ['eventtype' => $studenttype, 'userid' => $this->student1]));
        $this->assertStringContainsString('Alpha One', $DB->get_field('event', 'name', ['eventtype' => $teachertype]));

        $this->privacy_delete($scheduler, $this->student1);

        $this->assertFalse($DB->record_exists('event', ['eventtype' => $studenttype, 'userid' => $this->student1]));
        $this->assertTrue($DB->record_exists('event', ['eventtype' => $studenttype, 'userid' => $this->student2]));
        $teachername = $DB->get_field('event', 'name', ['eventtype' => $teachertype]);
        $this->assertStringNotContainsString('Alpha One', $teachername);
        $this->assertStringContainsString('Beta Two', $teachername);
    }

    /**
     * The last appointment of a slot deleted through the privacy API leaves no teacher event naming the student.
     */
    public function test_privacy_deletion_of_the_last_student_removes_the_teacher_event(): void {
        global $DB;

        $scheduler = $this->create_scheduler([], ['slotstudents' => [[$this->student1]]]);
        $slot = $this->first_slot($scheduler);
        $slot->save();
        $this->assertTrue($DB->record_exists('event', ['eventtype' => 'SSsup:' . $slot->id]));

        $this->privacy_delete($scheduler, $this->student1);

        $this->assertFalse($DB->record_exists('event', ['eventtype' => 'SSsup:' . $slot->id]));
        $this->assertFalse($DB->record_exists('event', ['eventtype' => 'SSstu:' . $slot->id]));
    }

    /**
     * An appointment deleted on its own, without saving its slot, takes the student's event and the student's name
     * from the teacher's event; the other student's event stays.
     */
    public function test_appointment_deletion_alone_clears_the_students_calendar_entries(): void {
        global $DB;

        $scheduler = $this->create_scheduler();
        $slot = $this->first_slot($scheduler);
        $slot->save();
        $studenttype = 'SSstu:' . $slot->id;
        $teachertype = 'SSsup:' . $slot->id;

        $slot->get_student_appointment($this->student1)->delete();

        $this->assertFalse($DB->record_exists('event', ['eventtype' => $studenttype, 'userid' => $this->student1]));
        $this->assertTrue($DB->record_exists('event', ['eventtype' => $studenttype, 'userid' => $this->student2]));
        $teachername = $DB->get_field('event', 'name', ['eventtype' => $teachertype]);
        $this->assertStringNotContainsString('Alpha One', $teachername);
        $this->assertStringContainsString('Beta Two', $teachername);
    }

    /**
     * Book both students into the slot's generated course group, as the booking observer does.
     *
     * @param scheduler $scheduler
     * @return int the group id
     */
    private function create_slot_group(scheduler $scheduler): int {
        global $DB;
        $slot = $this->first_slot($scheduler);
        event\booking_added::create_from_slot($slot)->trigger();
        $groupid = (int) $DB->get_field('scheduler_slots', 'coursegroupid', ['id' => $slot->id]);
        $this->assertTrue(groups_is_member($groupid, $this->student1));
        $this->assertTrue(groups_is_member($groupid, $this->student2));
        return $groupid;
    }

    /**
     * A privacy deletion takes the student out of the generated group; the other member stays.
     */
    public function test_privacy_deletion_removes_the_generated_group_membership(): void {
        $scheduler = $this->create_scheduler(['groupcreation' => 2]);
        $groupid = $this->create_slot_group($scheduler);

        $this->privacy_delete($scheduler, $this->student1);

        $this->assertFalse(groups_is_member($groupid, $this->student1));
        $this->assertTrue(groups_is_member($groupid, $this->student2));
    }

    /**
     * A teacher's removal of a booking takes the student out of the generated group without the student's event.
     */
    public function test_teacher_removal_removes_the_generated_group_membership(): void {
        $scheduler = $this->create_scheduler(['groupcreation' => 2]);
        $groupid = $this->create_slot_group($scheduler);

        $slot = $this->first_slot($scheduler);
        $slot->remove_appointment($slot->get_student_appointment($this->student1));
        $slot->save();

        $this->assertFalse(groups_is_member($groupid, $this->student1));
        $this->assertTrue(groups_is_member($groupid, $this->student2));
    }

    /**
     * Deleting a slot deletes its generated group, unless another slot still refers to that group.
     */
    public function test_slot_deletion_deletes_its_generated_group(): void {
        global $DB;

        $scheduler = $this->create_scheduler(['groupcreation' => 2], [
            'slottimes' => [time() + DAYSECS, time() + 2 * DAYSECS],
            'slotteachers' => [$this->teacherid, $this->teacherid],
            'slotexclusivity' => [3, 3],
            'slotstudents' => [[$this->student1, $this->student2], []],
        ]);
        $groupid = $this->create_slot_group($scheduler);
        $slots = $scheduler->get_all_slots();
        $second = end($slots);
        $DB->set_field('scheduler_slots', 'coursegroupid', $groupid, ['id' => $second->id]);

        $this->first_slot($scheduler)->delete();
        $this->assertTrue($DB->record_exists('groups', ['id' => $groupid]));

        $scheduler->get_slot($second->id)->delete();
        $this->assertFalse($DB->record_exists('groups', ['id' => $groupid]));
    }

    /**
     * A course reset that deletes the slots deletes their groups and calendar events.
     */
    public function test_course_reset_deletes_generated_groups_and_events(): void {
        global $DB;

        $scheduler = $this->create_scheduler(['groupcreation' => 2]);
        $groupid = $this->create_slot_group($scheduler);
        $slot = $this->first_slot($scheduler);
        $slot->save();
        $this->assertTrue($DB->record_exists('event', ['eventtype' => 'SSstu:' . $slot->id]));

        scheduler_reset_userdata((object) ['courseid' => $this->course->id, 'reset_scheduler_slots' => 1]);

        $this->assertFalse($DB->record_exists('groups', ['id' => $groupid]));
        $this->assertFalse($DB->record_exists_select(
            'event',
            'eventtype IN (?, ?)',
            ['SSstu:' . $slot->id, 'SSsup:' . $slot->id]
        ));
    }

    /**
     * The gradebook grade.
     *
     * @param scheduler $scheduler
     * @param int $userid
     * @return mixed
     */
    private function gradebook_grade(scheduler $scheduler, int $userid) {
        $info = grade_get_grades($this->course->id, 'mod', 'scheduler', $scheduler->id, $userid);
        return $info->items[0]->grades[$userid]->grade;
    }

    /**
     * When the last graded appointment of a student is deleted, the gradebook grade is cleared.
     */
    public function test_grade_is_cleared_when_the_last_graded_appointment_goes(): void {
        $scheduler = $this->create_scheduler(['grade' => 10]);
        $slot = $this->first_slot($scheduler);
        foreach ($slot->get_appointments() as $app) {
            $app->grade = 7;
            $app->save();
        }
        $this->assertEquals(7, $this->gradebook_grade($scheduler, $this->student1));

        $scheduler->delete_appointment($slot->get_student_appointment($this->student1)->id);
        $this->privacy_delete($scheduler, $this->student2);

        $this->assertNull($this->gradebook_grade($scheduler, $this->student1));
        $this->assertNull($this->gradebook_grade($scheduler, $this->student2));
    }

    /**
     * Scale grading with the "maximum" strategy keeps the highest grade, whatever the order of the appointments.
     */
    public function test_scale_grading_maximum(): void {
        $scale = $this->getDataGenerator()->create_scale(['scale' => 'Poor,Fair,Good']);
        $scheduler = $this->create_scheduler(['grade' => -$scale->id, 'gradingstrategy' => SCHEDULER_MAX_GRADE], [
            'slottimes' => [time() + DAYSECS, time() + 2 * DAYSECS],
            'slotteachers' => [$this->teacherid, $this->teacherid],
            'slotexclusivity' => [1, 1],
            'slotstudents' => [[$this->student1], [$this->student1]],
        ]);
        $grades = [3, 1];
        foreach ($scheduler->get_appointments_for_student($this->student1) as $app) {
            $app->grade = array_shift($grades);
            $app->save();
        }

        $this->assertEquals(3, $scheduler->get_user_grade($this->student1));
    }

    /**
     * Numeric grading with the "maximum" strategy keeps the highest grade, not the last one read.
     */
    public function test_numeric_grading_maximum(): void {
        $scheduler = $this->create_scheduler(['grade' => 10, 'gradingstrategy' => SCHEDULER_MAX_GRADE], [
            'slottimes' => [time() + DAYSECS, time() + 2 * DAYSECS, time() + 3 * DAYSECS],
            'slotteachers' => [$this->teacherid, $this->teacherid, $this->teacherid],
            'slotexclusivity' => [1, 1, 1],
            'slotstudents' => [[$this->student1], [$this->student1], [$this->student1]],
        ]);
        $grades = [3, 8, 5];
        foreach ($scheduler->get_appointments_for_student($this->student1) as $app) {
            $app->grade = array_shift($grades);
            $app->save();
        }

        $this->assertEquals(8, $scheduler->get_user_grade($this->student1));
    }

    /**
     * A slot booked after the purge selected it as unused is kept with its booking; the other unused slot goes.
     */
    public function test_purge_keeps_a_slot_booked_since_the_selection(): void {
        global $DB;
        require_once(__DIR__ . '/fixtures/lifecycle_booking_purge_scheduler.php');

        $past = time() - HOURSECS;
        $scheduler = $this->create_scheduler([], [
            'slottimes' => [$past, $past + MINSECS],
            'slotteachers' => [$this->teacherid, $this->teacherid],
            'slotexclusivity' => [3, 3],
            'slotstudents' => [[], []],
        ]);
        $ids = array_map(fn($slot) => (int) $slot->id, array_values($scheduler->get_all_slots()));
        sort($ids);
        lifecycle_booking_purge_scheduler::$bookedslotid = $ids[0];
        lifecycle_booking_purge_scheduler::$studentid = $this->student1;

        lifecycle_booking_purge_scheduler::free_late_unused_slots();

        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $ids[0]]));
        $this->assertTrue($DB->record_exists('scheduler_appointment', ['slotid' => $ids[0], 'studentid' => $this->student1]));
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $ids[1]]));
    }

    /**
     * The purge task deletes past unused slots through the model: note files and generated groups go too.
     */
    public function test_purge_deletes_unused_slots_with_their_files_and_groups(): void {
        global $DB;

        $past = time() - HOURSECS;
        $scheduler = $this->create_scheduler(['groupcreation' => 1], [
            'slottimes' => [$past, $past, time() + DAYSECS],
            'slotteachers' => [$this->teacherid, $this->teacherid, $this->teacherid],
            'slotexclusivity' => [3, 3, 3],
            'slotstudents' => [[], [$this->student1], []],
        ]);
        $slots = array_values($scheduler->get_all_slots());
        $unused = $slots[0]->starttime == $past && $slots[0]->get_appointment_count() == 0 ? $slots[0] : $slots[1];
        $groupid = (int) scheduler_create_coursegroup($unused);
        $this->add_file($scheduler, 'slotnote', (int) $unused->id);
        $sink = $this->redirectEvents();

        (new task\purge_unused_slots())->execute();

        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $unused->id]));
        $this->assertSame(0, $this->count_files($scheduler, 'slotnote', (int) $unused->id));
        $this->assertFalse($DB->record_exists('groups', ['id' => $groupid]));
        $this->assertSame(2, $DB->count_records('scheduler_slots', ['schedulerid' => $scheduler->id]));
        $deleted = array_filter($sink->get_events(), fn($e) => $e instanceof event\slot_deleted);
        $this->assertCount(1, $deleted);
    }

    /**
     * The reminder task marks only the reminder date, skips activities being deleted and survives a failing slot.
     */
    public function test_reminders_skip_deleted_activities_and_failing_slots(): void {
        global $DB;

        $soon = time() + HOURSECS;
        $scheduler = $this->create_scheduler([], [
            'slottimes' => [$soon, $soon + HOURSECS],
            'slotteachers' => [$this->teacherid, $this->teacherid],
            'slotexclusivity' => [1, 1],
            'slotstudents' => [[$this->student1], [$this->student2]],
        ]);
        $deleting = $this->create_scheduler([], ['slottimes' => [$soon], 'slotstudents' => [[$this->student1]]]);
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $deleting->get_cmid()]);
        $DB->set_field('scheduler_slots', 'emaildate', time() - MINSECS, []);

        $slots = $scheduler->get_all_slots();
        [$failing, $working] = [reset($slots), end($slots)];
        $DB->set_field('scheduler_slots', 'teacherid', 0, ['id' => $failing->id]);
        $deletingslot = $this->first_slot($deleting);

        $messages = $this->redirectMessages();
        $this->expectOutputRegex('/' . preg_quote('slot ' . $failing->id, '/') . '/');

        (new task\send_reminders())->execute();

        $this->assertEquals(-1, $DB->get_field('scheduler_slots', 'emaildate', ['id' => $working->id]));
        $this->assertGreaterThan(0, (int) $DB->get_field('scheduler_slots', 'emaildate', ['id' => $deletingslot->id]));
        $recipients = array_map(fn($m) => (int) $m->useridto, $messages->get_messages());
        $this->assertSame([$this->student2], $recipients);
    }

    /**
     * A course group created by someone else, with one member.
     *
     * @param string $name
     * @return \stdClass the group
     */
    private function create_foreign_group(string $name = 'Tutorial A'): \stdClass {
        $gen = $this->getDataGenerator();
        $group = $gen->create_group(['courseid' => $this->course->id, 'name' => $name]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->student1]);
        return $group;
    }

    /**
     * A group the plugin generates for a slot carries the plugin's id number.
     */
    public function test_generated_group_carries_the_plugin_marker(): void {
        global $DB;

        $scheduler = $this->create_scheduler(['groupcreation' => 2]);
        $groupid = $this->create_slot_group($scheduler);

        $idnumber = (string) $DB->get_field('groups', 'idnumber', ['id' => $groupid]);
        $this->assertStringStartsWith(course_group_helper::GENERATED_IDNUMBER_PREFIX, $idnumber);
        $this->assertTrue(course_group_helper::is_generated_group($groupid, (int) $this->course->id));
    }

    /**
     * A slot that names a group the plugin did not create (as a restore into a course with a group of the same
     * name leaves it) does not delete that group; the generated group of another slot is deleted.
     */
    public function test_slot_deletion_leaves_a_group_the_plugin_did_not_create(): void {
        global $DB;

        $scheduler = $this->create_scheduler(['groupcreation' => 2], [
            'slottimes' => [time() + DAYSECS, time() + 2 * DAYSECS],
            'slotteachers' => [$this->teacherid, $this->teacherid],
            'slotexclusivity' => [3, 3],
            'slotstudents' => [[$this->student1, $this->student2], [$this->student2]],
        ]);
        $generated = $this->create_slot_group($scheduler);
        $foreign = $this->create_foreign_group();
        $slots = array_values($scheduler->get_all_slots());
        $DB->set_field('scheduler_slots', 'coursegroupid', $foreign->id, ['id' => $slots[1]->id]);

        $scheduler->get_slot($slots[1]->id)->delete();

        $this->assertTrue($DB->record_exists('groups', ['id' => $foreign->id]));
        $this->assertTrue(groups_is_member($foreign->id, $this->student1));

        // Control: the generated group goes with its slot.
        $scheduler->get_slot($slots[0]->id)->delete();
        $this->assertFalse($DB->record_exists('groups', ['id' => $generated]));
    }

    /**
     * Bookings of a slot that names a group the plugin did not create neither add students to it nor remove
     * its members: the slot gets a generated group of its own.
     */
    public function test_bookings_never_change_a_group_the_plugin_did_not_create(): void {
        global $DB;

        $scheduler = $this->create_scheduler(['groupcreation' => 2]);
        $foreign = $this->create_foreign_group();
        $slot = $this->first_slot($scheduler);
        $DB->set_field('scheduler_slots', 'coursegroupid', $foreign->id, ['id' => $slot->id]);

        event\booking_added::create_from_slot($slot)->trigger();

        $this->assertFalse(groups_is_member($foreign->id, $this->student2));
        $ownid = (int) $DB->get_field('scheduler_slots', 'coursegroupid', ['id' => $slot->id]);
        $this->assertNotEquals((int) $foreign->id, $ownid);
        $this->assertTrue(course_group_helper::is_generated_group($ownid, (int) $this->course->id));
        $this->assertTrue(groups_is_member($ownid, $this->student2));

        // The cancelled student keeps the membership of the foreign group; the generated group loses them.
        $DB->set_field('scheduler_slots', 'coursegroupid', $foreign->id, ['id' => $slot->id]);
        course_group_helper::remove_booked_students($slot, (object) ['studentid' => $this->student1, 'bookinggroupid' => 0]);
        $this->assertTrue(groups_is_member($foreign->id, $this->student1));

        $DB->set_field('scheduler_slots', 'coursegroupid', $ownid, ['id' => $slot->id]);
        course_group_helper::remove_booked_students($slot, (object) ['studentid' => $this->student2, 'bookinggroupid' => 0]);
        $this->assertFalse(groups_is_member($ownid, $this->student2));
    }

    /**
     * The upgrade marks a group generated before the marker existed (named after its own slot), and leaves a
     * group named after another slot (a restore's mapping) and a group whose id number someone set.
     */
    public function test_legacy_generated_groups_are_marked(): void {
        global $DB;

        $scheduler = $this->create_scheduler(['groupcreation' => 2], [
            'slottimes' => [time() + DAYSECS, time() + 2 * DAYSECS, time() + 3 * DAYSECS],
            'slotteachers' => [$this->teacherid, $this->teacherid, $this->teacherid],
            'slotexclusivity' => [3, 3, 3],
            'slotstudents' => [[], [], []],
        ]);
        $slots = array_values($scheduler->get_all_slots());
        $gen = $this->getDataGenerator();
        $legacy = $gen->create_group([
            'courseid' => $this->course->id,
            'name' => scheduler_create_coursegroupname($scheduler->name, $slots[0]->starttime, $slots[0]->id),
        ]);
        $mapped = $gen->create_group([
            'courseid' => $this->course->id,
            'name' => scheduler_create_coursegroupname($scheduler->name, $slots[1]->starttime, $slots[1]->id + 1000),
        ]);
        $named = $gen->create_group([
            'courseid' => $this->course->id,
            'name' => scheduler_create_coursegroupname($scheduler->name, $slots[2]->starttime, $slots[2]->id),
            'idnumber' => 'TEACHER-SET',
        ]);
        foreach ([$legacy, $mapped, $named] as $i => $group) {
            $DB->set_field('scheduler_slots', 'coursegroupid', $group->id, ['id' => $slots[$i]->id]);
        }

        $this->assertSame(1, course_group_helper::mark_legacy_generated_groups());

        $this->assertTrue(course_group_helper::is_generated_group((int) $legacy->id, (int) $this->course->id));
        $this->assertFalse(course_group_helper::is_generated_group((int) $mapped->id, (int) $this->course->id));
        $this->assertSame('TEACHER-SET', $DB->get_field('groups', 'idnumber', ['id' => $named->id]));
    }

    /**
     * One slot whose purge fails is reported, and the run goes on with the next slot.
     */
    public function test_purge_goes_on_after_a_failing_slot(): void {
        global $DB;

        require_once(__DIR__ . '/fixtures/lifecycle_failing_purge_scheduler.php');

        $past = time() - HOURSECS;
        $scheduler = $this->create_scheduler([], [
            'slottimes' => [$past, $past + 60],
            'slotteachers' => [$this->teacherid, $this->teacherid],
            'slotexclusivity' => [3, 3],
            'slotstudents' => [[], []],
        ]);
        $ids = array_map('intval', array_keys($DB->get_records('scheduler_slots', ['schedulerid' => $scheduler->id], 'id')));
        lifecycle_failing_purge_scheduler::$failingslotid = $ids[0];
        $this->expectOutputRegex('/' . preg_quote('slot ' . $ids[0], '/') . '/');

        lifecycle_failing_purge_scheduler::free_late_unused_slots();

        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $ids[0]]));
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $ids[1]]));
    }

    /**
     * A reminder that fails for one student of a slot still reaches the others; the slot is marked sent once.
     */
    public function test_reminders_reach_every_student_when_one_fails(): void {
        global $DB;

        $scheduler = $this->create_scheduler([], [
            'slottimes' => [time() + HOURSECS],
            'slotteachers' => [$this->teacherid],
            'slotexclusivity' => [3],
            'slotstudents' => [[]],
        ]);
        $slot = $this->first_slot($scheduler);
        $missinguser = (int) $DB->get_field_sql('SELECT MAX(id) FROM {user}') + 100;
        foreach ([$missinguser, $this->student2] as $studentid) {
            $DB->insert_record('scheduler_appointment', (object) [
                'slotid' => $slot->id,
                'studentid' => $studentid,
                'attended' => 0,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }
        $DB->set_field('scheduler_slots', 'emaildate', time() - MINSECS, ['id' => $slot->id]);

        $messages = $this->redirectMessages();
        $this->expectOutputRegex('/' . preg_quote('student ' . $missinguser, '/') . '/');

        (new task\send_reminders())->execute();

        $recipients = array_map(fn($m) => (int) $m->useridto, $messages->get_messages());
        $this->assertSame([$this->student2], $recipients);
        $this->assertEquals(-1, $DB->get_field('scheduler_slots', 'emaildate', ['id' => $slot->id]));
    }
}
