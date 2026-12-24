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
 * Tests of restore, course reset, course deletion, the background tasks and the repair of stored data.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use mod_scheduler\local\repair;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/scheduler/lib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * What a restore, a course reset, a deletion, a task and the upgrade leave in the database.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(repair::class)]
#[CoversClass(task\repair_scheduler::class)]
#[CoversClass(task\send_reminders::class)]
#[CoversClass(scheduler::class)]
#[CoversClass(slot::class)]
#[CoversClass(courseformat\overview::class)]
#[CoversFunction('scheduler_reset_userdata')]
#[CoversFunction('scheduler_delete_instance')]
#[CoversFunction('scheduler_grade_item_update')]
final class stored_data_lifecycle_test extends \advanced_testcase {
    /** @var \stdClass course that starts on 2027-03-01 */
    private $course;
    /** @var \stdClass editing teacher */
    private $teacher;
    /** @var \stdClass[] two students */
    private $students = [];

    /**
     * Create the course and its users.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        // The bins back up what is deleted; the temporary tables of that backup are not these tests' subject.
        set_config('coursebinenable', 0, 'tool_recyclebin');
        set_config('categorybinenable', 0, 'tool_recyclebin');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['startdate' => make_timestamp(2027, 3, 1)]);
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->students = [$gen->create_and_enrol($this->course, 'student'), $gen->create_and_enrol($this->course, 'student')];
    }

    /**
     * Create an activity with one slot booked by both students, their calendar events written.
     *
     * @param array $record activity fields
     * @return scheduler
     */
    private function make_scheduler(array $record = []): scheduler {
        $instance = $this->getDataGenerator()->create_module('scheduler', $record + ['course' => $this->course->id], [
            'slottimes' => [time() + DAYSECS],
            'slotteachers' => [$this->teacher->id],
            'slotexclusivity' => [3],
            'slotstudents' => [[$this->students[0]->id, $this->students[1]->id]],
        ]);
        $scheduler = scheduler::load_by_id($instance->id);
        self::slot($scheduler)->save();
        return $scheduler;
    }

    /**
     * Book a student in a second slot of an activity.
     *
     * @param scheduler $scheduler
     * @param \stdClass $student
     * @return model\appointment[] both appointments of the student
     */
    private function book_again(scheduler $scheduler, \stdClass $student): array {
        $slot = new slot($scheduler);
        foreach (['teacherid' => $this->teacher->id, 'starttime' => time() + 2 * DAYSECS, 'duration' => 10] as $field => $value) {
            $slot->$field = $value;
        }
        $slot->appointmentlocation = '';
        $slot->create_appointment()->studentid = $student->id;
        $slot->save();
        return array_values($scheduler->get_appointments_for_student($student->id));
    }

    /**
     * The first slot of an activity.
     *
     * @param scheduler $scheduler
     * @return slot
     */
    private static function slot(scheduler $scheduler): slot {
        return $scheduler->get_all_slots()[0];
    }

    /**
     * Back up the course and restore it as a new one.
     *
     * @param int $startdate start of the new course, 0 to keep the dates
     * @param bool $groups whether the groups go with it
     * @return scheduler the activity of the new course
     */
    private function restore_as_new(int $startdate = 0, bool $groups = true): scheduler {
        global $CFG, $DB, $USER;
        $CFG->keeptempdirectoriesonbackup = 1;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value(true);
        $bc->get_plan()->get_setting('groups')->set_value($groups);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $newid = \restore_dbops::create_new_course('Restored', 'restored' . $backupid, $this->course->category);
        $rc = new \restore_controller(
            $backupid,
            $newid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        if ($startdate) {
            $rc->get_plan()->get_setting('course_startdate')->set_value($startdate);
        }
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return scheduler::load_by_id($DB->get_field('scheduler', 'id', ['course' => $newid], MUST_EXIST));
    }

    /**
     * The calendar events of an activity as "type of the current slot id or other:user" strings, sorted.
     *
     * @param scheduler $scheduler
     * @return string[]
     */
    private static function events(scheduler $scheduler): array {
        global $DB;
        $events = [];
        foreach ($DB->get_records('event', ['modulename' => 'scheduler', 'instance' => $scheduler->id]) as $event) {
            $events[] = $event->eventtype . ' ' . $event->userid;
        }
        sort($events);
        return $events;
    }

    /**
     * The events a slot booked by both students has.
     *
     * @param slot $slot
     * @return string[]
     */
    private function expected_events(slot $slot): array {
        $events = [
            "SSstu:{$slot->id} {$this->students[0]->id}",
            "SSstu:{$slot->id} {$this->students[1]->id}",
            "SSsup:{$slot->id} {$this->teacher->id}",
        ];
        sort($events);
        return $events;
    }

    /**
     * A restored activity has the events of its own slots, for every booked student, and those of the original stay as
     * they are whatever is done in the copy.
     */
    public function test_restored_events_belong_to_the_restored_slots(): void {
        $original = $this->make_scheduler();
        $before = self::events($original);
        $this->assertSame($this->expected_events(self::slot($original)), $before);

        $copy = $this->restore_as_new();

        $slot = self::slot($copy);
        $this->assertSame($this->expected_events($slot), self::events($copy));
        $this->assertSame($before, self::events($original));

        // Cancelling in the copy leaves the student no event there, and the original's alone.
        $copy->delete_appointment($slot->get_student_appointment($this->students[0]->id)->id);
        $this->assertNotContains((string) $this->students[0]->id, array_map(fn($e) => explode(' ', $e)[1], self::events($copy)));
        $this->assertSame($before, self::events($original));
    }

    /**
     * An event of another activity that carries this slot's type, as an earlier restore left it, is neither moved nor
     * deleted with this slot.
     */
    public function test_slot_events_do_not_cross_activities(): void {
        global $DB;
        $scheduler = $this->make_scheduler();
        $other = $this->make_scheduler();
        $slot = self::slot($scheduler);
        $strays = [];
        foreach (["SSstu:{$slot->id}" => $this->students[0], "SSsup:{$slot->id}" => $this->teacher] as $type => $user) {
            $event = $DB->get_record('event', ['eventtype' => $type, 'userid' => $user->id], '*', MUST_EXIST);
            unset($event->id);
            $event->instance = $other->id;
            $strays[] = $DB->insert_record('event', $event);
        }
        $kept = fn(): int => $DB->count_records_select(
            'event',
            'instance = :instance AND id IN (:id1, :id2)',
            ['instance' => $other->id, 'id1' => $strays[0], 'id2' => $strays[1]]
        );

        $slot->save();
        $this->assertSame(2, $kept());
        $scheduler->delete_appointment($slot->get_student_appointment($this->students[0]->id)->id);
        $this->assertSame(2, $kept());
        self::slot($scheduler)->delete();
        $this->assertSame(2, $kept());
        $this->assertSame([], self::events($scheduler));
    }

    /**
     * A restore turns the old "no grade" -1 into no grade and keeps a real one.
     */
    public function test_restore_clears_the_placeholder_grade(): void {
        global $DB;
        $scheduler = $this->make_scheduler(['grade' => 100]);
        $DB->set_field('scheduler_appointment', 'grade', -1, ['studentid' => $this->students[0]->id]);
        $DB->set_field('scheduler_appointment', 'grade', 80, ['studentid' => $this->students[1]->id]);

        $slot = self::slot($this->restore_as_new());

        $this->assertNull($slot->get_student_appointment($this->students[0]->id)->grade);
        $this->assertEquals(80, $slot->get_student_appointment($this->students[1]->id)->grade);
    }

    /**
     * A restore that clears a -1 computes the gradebook again, where core restored the mean that counted it; one with
     * nothing to clear keeps the gradebook of the backup.
     */
    public function test_restore_corrects_the_gradebook_of_a_placeholder_grade(): void {
        global $DB;
        $scheduler = $this->make_scheduler(['grade' => 100]);
        $student = $this->students[0];
        [$app1, $app2] = $this->book_again($scheduler, $student);
        $app1->grade = 80;
        $app1->save();
        $app2->grade = -1;
        $app2->save();
        $grade = fn(scheduler $of) => grade_get_grades($of->courseid, 'mod', 'scheduler', $of->id, $student->id)
            ->items[0]->grades[$student->id]->grade;
        $this->assertEquals(39.5, $grade($scheduler));

        $this->assertEquals(80, $grade($this->restore_as_new()));

        $DB->set_field('scheduler_appointment', 'grade', null, ['id' => $app2->id]);
        $this->assertEquals(39.5, $grade($this->restore_as_new()));
    }

    /**
     * With a later start date, a reminder already sent stays sent, and one still to be sent moves with the slot.
     */
    public function test_restore_keeps_a_sent_reminder_sent(): void {
        global $DB;
        $scheduler = $this->make_scheduler();
        $slotid = self::slot($scheduler)->id;
        $shift = 365 * DAYSECS;
        $DB->set_field('scheduler_slots', 'emaildate', -1, ['id' => $slotid]);
        $copy = $this->restore_as_new($this->course->startdate + $shift);
        $slot = self::slot($copy);
        $this->assertEquals(self::slot($scheduler)->starttime + $shift, $slot->starttime);
        $this->assertSame(-1, (int) $slot->emaildate);
        $sink = $this->redirectMessages();
        (new task\send_reminders())->execute();
        $this->assertCount(0, $sink->get_messages());
        $sink->close();

        $due = time() + HOURSECS;
        $DB->set_field('scheduler_slots', 'emaildate', $due, ['id' => $slotid]);
        $this->assertSame($due + $shift, (int) self::slot($this->restore_as_new($this->course->startdate + $shift))->emaildate);
    }

    /**
     * Group booking bound to a grouping the restore does not bring is off in the copy, not open to every group; with
     * the grouping restored it is bound to the new one.
     */
    public function test_restore_without_the_booking_grouping(): void {
        global $DB;
        set_config('groupscheduling', 1, 'mod_scheduler');
        $grouping = $this->getDataGenerator()->create_grouping(['courseid' => $this->course->id]);
        $this->make_scheduler(['bookingrouping' => $grouping->id]);

        $copy = $this->restore_as_new(0, false);
        $this->assertSame(-1, (int) $copy->bookingrouping);
        $this->assertFalse($copy->is_group_scheduling_enabled());

        $copy = $this->restore_as_new();
        $newid = $DB->get_field('groupings', 'id', ['courseid' => $copy->courseid], MUST_EXIST);
        $this->assertSame((int) $newid, (int) $copy->bookingrouping);
    }

    /**
     * An activity whose booking grouping was deleted can be duplicated; the copy books for no group.
     */
    public function test_duplicate_with_a_deleted_booking_grouping(): void {
        global $DB;
        $grouping = $this->getDataGenerator()->create_grouping(['courseid' => $this->course->id]);
        $scheduler = $this->make_scheduler(['bookingrouping' => $grouping->id]);
        $duplicate = fn(): int => (int) $DB->get_field(
            'scheduler',
            'bookingrouping',
            ['id' => \core_courseformat\formatactions::cm($this->course)->duplicate((int) $scheduler->cmid)->instance],
            MUST_EXIST
        );
        $this->assertSame((int) $grouping->id, $duplicate());

        groups_delete_grouping($grouping->id);
        $this->assertSame(-1, $duplicate());
    }

    /**
     * A course reset with a new start date moves the booking period with it, alone or beside the deletion of the slots;
     * a period that was not set stays unset.
     */
    public function test_reset_moves_the_booking_period(): void {
        $start = make_timestamp(2027, 3, 1);
        $shift = 30 * DAYSECS;
        $set = $this->make_scheduler(['bookingstart' => $start, 'bookingend' => $start + WEEKSECS]);
        $unset = $this->make_scheduler();
        $data = ['courseid' => $this->course->id, 'timeshift' => $shift];

        $status = scheduler_reset_userdata((object) $data);
        $this->assertSame([get_string('date')], array_column($status, 'item'));
        $this->assertEquals($start + $shift, scheduler::load_by_id($set->id)->bookingstart);
        $this->assertEquals($start + WEEKSECS + $shift, scheduler::load_by_id($set->id)->bookingend);
        $this->assertEquals(0, scheduler::load_by_id($unset->id)->bookingstart);

        scheduler_reset_userdata((object) ($data + ['reset_scheduler_slots' => 1]));
        $this->assertEquals($start + 2 * $shift, scheduler::load_by_id($set->id)->bookingstart);

        // Control: a reset that keeps the dates moves nothing.
        $this->assertSame([], scheduler_reset_userdata((object) ['courseid' => $this->course->id, 'timeshift' => 0]));
        $this->assertEquals($start + 2 * $shift, scheduler::load_by_id($set->id)->bookingstart);
    }

    /**
     * Deleting a course with a graded activity leaves no gradebook row of that course, and no row of the activity.
     */
    public function test_course_deletion_leaves_no_gradebook_rows(): void {
        global $DB;
        $scheduler = $this->make_scheduler(['grade' => 100]);
        $app = self::slot($scheduler)->get_appointments()[0];
        $app->grade = 50;
        $app->save();
        $courseid = $this->course->id;
        $this->assertNotSame(0, $DB->count_records('grade_items', ['courseid' => $courseid]));

        delete_course($courseid, false, false);

        $this->assertSame(0, $DB->count_records('grade_items', ['courseid' => $courseid]));
        $this->assertSame(0, $DB->count_records('grade_categories', ['courseid' => $courseid]));
        foreach (['scheduler', 'scheduler_slots', 'scheduler_appointment'] as $table) {
            $this->assertSame(0, $DB->count_records($table), $table);
        }
    }

    /**
     * The deletion of the activity alone takes its grade item; that of its slots alone keeps the item and clears the grades.
     */
    public function test_activity_deletion_takes_its_grade_item(): void {
        global $DB;
        $item = ['itemmodule' => 'scheduler', 'courseid' => $this->course->id];
        $scheduler = $this->make_scheduler(['grade' => 100]);
        $app = self::slot($scheduler)->get_appointments()[0];
        $app->grade = 50;
        $app->save();
        $info = fn() => grade_get_grades($this->course->id, 'mod', 'scheduler', $scheduler->id, $app->studentid);
        $this->assertEquals(50, $info()->items[0]->grades[$app->studentid]->grade);

        $scheduler->delete_all_slots();
        $this->assertSame(1, $DB->count_records('grade_items', $item));
        $this->assertNull($info()->items[0]->grades[$app->studentid]->grade);

        \core_courseformat\formatactions::cm($this->course)->delete((int) $scheduler->cmid);
        $this->assertSame(0, $DB->count_records('grade_items', $item));
        $this->assertSame(1, $DB->count_records('grade_categories', ['courseid' => $this->course->id]));
    }

    /**
     * An activity row that lost its course module, which core passes on purpose when a course is deleted, is deleted with
     * its slots, bookings and events, and those of another activity stay.
     */
    public function test_activity_without_course_module_is_deleted(): void {
        global $DB;
        $orphan = $this->make_scheduler();
        $kept = $this->make_scheduler();
        $DB->delete_records('course_modules', ['id' => $orphan->cmid]);

        $this->assertTrue(scheduler_delete_instance($orphan->id));

        $this->assertSame([(int) $kept->id], array_map('intval', $DB->get_fieldset('scheduler', 'id', [])));
        $this->assertSame(1, $DB->count_records('scheduler_slots'));
        $this->assertSame(2, $DB->count_records('scheduler_appointment'));
        $this->assertSame([], self::events($orphan));
        $this->assertSame($this->expected_events(self::slot($kept)), self::events($kept));
    }

    /**
     * No reminder goes out for a course or an activity the student cannot open, and it is still due once they can.
     *
     * @param string $table
     * @param string $field
     * @param int $closed the value that closes the course or activity
     */
    #[DataProvider('closed_places')]
    public function test_no_reminder_for_a_closed_course_or_activity(string $table, string $field, int $closed): void {
        global $DB;
        $scheduler = $this->make_scheduler();
        $slotid = self::slot($scheduler)->id;
        $DB->set_field('scheduler_slots', 'emaildate', time() - HOURSECS, ['id' => $slotid]);
        $id = $table === 'course' ? $this->course->id : $scheduler->cmid;
        $run = function (): int {
            $sink = $this->redirectMessages();
            (new task\send_reminders())->execute();
            $count = $sink->count();
            $sink->close();
            return $count;
        };

        $DB->set_field($table, $field, $closed, ['id' => $id]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame(0, $run());
        $this->assertGreaterThan(0, (int) $DB->get_field('scheduler_slots', 'emaildate', ['id' => $slotid]));

        $DB->set_field($table, $field, 1 - $closed, ['id' => $id]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame(2, $run());
        $this->assertSame(-1, (int) $DB->get_field('scheduler_slots', 'emaildate', ['id' => $slotid]));
    }

    /**
     * The flags that close a course or an activity to its students.
     *
     * @return array
     */
    public static function closed_places(): array {
        return [
            'course being deleted' => ['course', 'deletioninprogress', 1],
            'hidden course' => ['course', 'visible', 0],
            'hidden activity' => ['course_modules', 'visible', 0],
        ];
    }

    /**
     * An activity available but not shown on the course page still reminds, and only the students its restriction admits.
     */
    public function test_reminders_follow_the_restriction_of_the_activity(): void {
        global $CFG, $DB;
        $CFG->enableavailability = 1;
        $scheduler = $this->make_scheduler();
        $DB->set_field('scheduler_slots', 'emaildate', time() - HOURSECS, ['schedulerid' => $scheduler->id]);
        $gen = $this->getDataGenerator();
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->students[1]->id]);
        $restriction = \core_availability\tree::get_root_json([\availability_group\condition::get_json($group->id)]);
        $DB->update_record('course_modules', [
            'id' => $scheduler->cmid,
            'visibleoncoursepage' => 0,
            'availability' => json_encode($restriction),
        ]);
        rebuild_course_cache($this->course->id, true);

        $sink = $this->redirectMessages();
        (new task\send_reminders())->execute();
        $recipients = array_map(fn($message) => (int) $message->useridto, $sink->get_messages());
        $sink->close();
        $this->assertSame([(int) $this->students[1]->id], $recipients);
    }

    /**
     * The overview and the list of students to schedule read the database as often for many students as for few, and the
     * list keeps the rules of the booking limit.
     */
    public function test_students_for_scheduling_reads_do_not_grow(): void {
        global $DB, $PAGE;
        $gen = $this->getDataGenerator();
        $PAGE->set_url('/course/view.php');
        $reads = function (scheduler $scheduler) use ($DB, $PAGE): int {
            $modinfo = get_fast_modinfo($this->course->id);
            $overview = new courseformat\overview(
                $modinfo->get_cm($scheduler->cmid),
                \core\di::get(\core\output\renderer_helper::class)
            );
            $overview->get_extra_overview_items();
            $before = $DB->perf_get_reads();
            $overview->get_extra_overview_items();
            return $DB->perf_get_reads() - $before;
        };
        set_config('groupscheduling', 1, 'mod_scheduler');
        $limited = $this->make_scheduler(['maxbookings' => 1]);
        $ingroups = $this->make_scheduler(['maxbookings' => 1, 'bookingrouping' => 0]);
        $few = [$reads($limited), $reads($ingroups)];
        for ($i = 0; $i < 10; $i++) {
            $gen->create_and_enrol($this->course, 'student');
            $gen->create_group(['courseid' => $this->course->id]);
        }
        $this->assertSame($few, [$reads($limited), $reads($ingroups)]);
        $this->assertCount(10, $limited->get_students_for_scheduling());
    }

    /**
     * Who may still book: with one booking "at a time" an attended booking frees the student, with one booking in all it
     * does not; without a limit everybody may, and only those without a booking must.
     */
    public function test_students_for_scheduling_follow_the_booking_limit(): void {
        global $DB;
        [$first, $second] = $this->students;
        $third = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $may = function (scheduler $scheduler, bool $onlymandatory = false): array {
            $ids = array_keys($scheduler->get_students_for_scheduling('', 0, $onlymandatory));
            sort($ids);
            return $ids;
        };
        foreach (['onetime' => [$first->id, $third->id], 'oneonly' => [$third->id]] as $mode => $expected) {
            $scheduler = $this->make_scheduler(['maxbookings' => 1, 'schedulermode' => $mode]);
            $appid = self::slot($scheduler)->get_student_appointment($first->id)->id;
            $DB->set_field('scheduler_appointment', 'attended', 1, ['id' => $appid]);
            $this->assertEquals($expected, $may($scheduler), $mode);
        }
        $scheduler = $this->make_scheduler(['maxbookings' => 0]);
        $this->assertEquals([$first->id, $second->id, $third->id], $may($scheduler));
        $this->assertEquals([$third->id], $may($scheduler, true));
        $scheduler = $this->make_scheduler(['maxbookings' => 2]);
        $this->assertEquals([$first->id, $second->id, $third->id], $may($scheduler));
    }

    /**
     * Which groups may still book: one that booked may not, unless "at a time" and attended; a booking from before
     * groups were recorded counts for the groups of its student.
     */
    public function test_groups_for_scheduling(): void {
        global $DB;
        set_config('groupscheduling', 1, 'mod_scheduler');
        $gen = $this->getDataGenerator();
        $groups = [];
        foreach ([0, 1] as $i) {
            $groups[$i] = $gen->create_group(['courseid' => $this->course->id]);
            $gen->create_group_member(['groupid' => $groups[$i]->id, 'userid' => $this->students[$i]->id]);
        }
        $scheduler = $this->make_scheduler(['bookingrouping' => 0, 'schedulermode' => 'onetime']);
        $may = fn(): array => array_map('intval', array_keys($scheduler->get_groups_for_scheduling()));
        $set = fn(string $field, int $value, int $i) => $DB->set_field(
            'scheduler_appointment',
            $field,
            $value,
            ['studentid' => $this->students[$i]->id]
        );
        $ids = array_map(fn($group) => (int) $group->id, $groups);

        $this->assertEqualsCanonicalizing($ids, $may());
        $set('bookinggroupid', $ids[0], 0);
        $this->assertSame([$ids[1]], $may());
        $set('attended', 1, 0);
        $this->assertEqualsCanonicalizing($ids, $may());
        $set('bookinggroupid', -1, 1);
        $this->assertSame([$ids[0]], $may());
        $set('attended', 1, 1);
        $this->assertEqualsCanonicalizing($ids, $may());
        $scheduler->schedulermode = 'oneonly';
        $this->assertSame([], $may());
    }

    /**
     * A booking or a grade leaves the ID number the teacher gave the grade item, and puts back one an earlier version
     * replaced by the course module's id.
     */
    public function test_grade_item_keeps_its_id_number(): void {
        global $DB;
        $scheduler = $this->make_scheduler(['grade' => 100]);
        $item = ['itemmodule' => 'scheduler', 'iteminstance' => $scheduler->id];
        $number = fn() => $DB->get_field('grade_items', 'idnumber', $item);
        $grade = function () use ($scheduler): void {
            $app = self::slot($scheduler)->get_appointments()[0];
            $app->grade = ((int) $app->grade) + 1;
            $app->save();
        };

        set_coursemodule_idnumber($scheduler->cmid, 'INTERVIEW');
        $DB->set_field('grade_items', 'idnumber', 'INTERVIEW', ['itemmodule' => 'scheduler']);
        $grade();
        $this->assertSame('INTERVIEW', $number());

        $DB->set_field('grade_items', 'idnumber', $scheduler->cmid, ['itemmodule' => 'scheduler']);
        $grade();
        $this->assertSame('INTERVIEW', $number());

        set_coursemodule_idnumber($scheduler->cmid, '');
        $grade();
        $this->assertSame('', (string) $number());
    }

    /**
     * Run the repair tasks queued.
     *
     * @return int[] the activities repaired, sorted
     */
    private function run_repairs(): array {
        $ids = [];
        foreach (\core\task\manager::get_adhoc_tasks(task\repair_scheduler::class) as $task) {
            $ids[] = (int) $task->get_custom_data()->schedulerid;
        }
        $this->runAdhocTasks(task\repair_scheduler::class);
        sort($ids);
        return $ids;
    }

    /**
     * The repair turns exactly the -1 grades into no grade and computes the gradebook of those activities again.
     */
    public function test_repair_clears_the_placeholder_grades(): void {
        global $DB;
        $broken = $this->make_scheduler(['grade' => 100]);
        $sound = $this->make_scheduler(['grade' => 100]);
        $student = $this->students[0];
        [$app1, $app2] = $this->book_again($broken, $student);
        $app1->grade = 80;
        $app1->save();
        $app2->grade = -1;
        $app2->save();
        $grade = fn() => grade_get_grades($this->course->id, 'mod', 'scheduler', $broken->id, $student->id)
            ->items[0]->grades[$student->id]->grade;
        $this->assertEquals(39.5, $grade());
        $before = $DB->get_records_select_menu('scheduler_appointment', 'id <> ?', [$app2->id], 'id', 'id, grade');

        repair::queue_all();

        $this->assertNull($DB->get_field('scheduler_appointment', 'grade', ['id' => $app2->id], MUST_EXIST));
        $this->assertSame(
            $before,
            $DB->get_records_select_menu('scheduler_appointment', 'id <> ?', [$app2->id], 'id', 'id, grade')
        );
        $this->assertSame([(int) $broken->id], $this->run_repairs());
        $this->assertEquals(80, $grade());

        // Nothing left to repair, nothing queued.
        repair::queue_all();
        $this->assertSame([], $this->run_repairs());
    }

    /**
     * The repair finds the activities whose events an earlier restore left wrong (another slot's id, a missing or a double
     * event) and builds them again; sound activities, attended bookings and other events are not touched.
     */
    public function test_repair_rebuilds_the_wrong_events(): void {
        global $DB;
        $make = fn() => $this->make_scheduler();
        [$stale, $missing, $double, $sound, $attended] = [$make(), $make(), $make(), $make(), $make()];
        [$foreignteacher, $gone] = [$make(), $make()];
        $type = fn(scheduler $scheduler): string => 'SSstu:' . self::slot($scheduler)->id;
        // Restored with the id of a slot of another activity.
        $DB->set_field('event', 'eventtype', $type($sound), ['eventtype' => $type($stale), 'userid' => $this->students[0]->id]);
        // Only the teacher's event is another slot's: no student misses one.
        $DB->set_field(
            'event',
            'eventtype',
            'SSsup:' . self::slot($sound)->id,
            ['eventtype' => 'SSsup:' . self::slot($foreignteacher)->id]
        );
        // Events of a slot that does not exist, and an attended booking, which misses no event.
        $DB->set_field('event', 'eventtype', 'SSstu:999999', ['eventtype' => $type($gone)]);
        $DB->set_field('scheduler_appointment', 'attended', 1, ['slotid' => self::slot($gone)->id]);
        $DB->delete_records('event', ['eventtype' => $type($missing), 'userid' => $this->students[1]->id]);
        $event = $DB->get_record('event', ['eventtype' => $type($double), 'userid' => $this->students[0]->id]);
        unset($event->id);
        $DB->insert_record('event', $event);
        $DB->set_field('scheduler_appointment', 'attended', 1, ['slotid' => self::slot($attended)->id]);
        self::slot($attended)->save();
        $this->assertSame([], self::events($attended));
        $soundids = $DB->get_fieldset('event', 'id', ['instance' => $sound->id]);

        repair::queue_all();

        $expected = [
            (int) $stale->id, (int) $missing->id, (int) $double->id, (int) $foreignteacher->id, (int) $gone->id,
        ];
        sort($expected);
        $this->assertSame($expected, $this->run_repairs());
        foreach ([$stale, $missing, $double, $foreignteacher, $sound] as $scheduler) {
            $this->assertSame($this->expected_events(self::slot($scheduler)), self::events($scheduler));
        }
        $this->assertEqualsCanonicalizing($soundids, $DB->get_fieldset('event', 'id', ['instance' => $sound->id]));
        $this->assertSame([], self::events($attended));
        $this->assertSame([], self::events($gone));
        repair::queue_all();
        $this->assertSame([], $this->run_repairs());
    }

    /**
     * The repair closes to the course the generated groups of anonymous slots, keeping them usable in activities; the
     * groups of the other slots, and one whose visibility was changed by hand, stay.
     */
    public function test_repair_hides_the_groups_of_anonymous_slots(): void {
        global $DB;
        $groups = [];
        foreach ([SCHEDULER_VISIBILITY_ANONYMOUS, SCHEDULER_VISIBILITY_ANONYMOUS, SCHEDULER_VISIBILITY_SLOT] as $i => $visibility) {
            $scheduler = $this->make_scheduler(['groupcreation' => 2, 'visibility' => $visibility]);
            course_group_helper::add_booked_students(self::slot($scheduler));
            $groups[$i] = (int) $DB->get_field('scheduler_slots', 'coursegroupid', ['schedulerid' => $scheduler->id]);
        }
        $visibility = fn(int $i): int => (int) $DB->get_field('groups', 'visibility', ['id' => $groups[$i]], MUST_EXIST);
        // As the earlier versions created them.
        $DB->set_field('groups', 'visibility', GROUPS_VISIBILITY_ALL, []);
        $DB->set_field('groups', 'participation', 1, []);
        $DB->set_field('groups', 'visibility', GROUPS_VISIBILITY_NONE, ['id' => $groups[1]]);

        repair::queue_all();
        $this->assertCount(1, $this->run_repairs());

        $this->assertSame((int) GROUPS_VISIBILITY_MEMBERS, $visibility(0));
        $this->assertSame(1, (int) $DB->get_field('groups', 'participation', ['id' => $groups[0]]));
        $this->assertSame((int) GROUPS_VISIBILITY_NONE, $visibility(1));
        $this->assertSame((int) GROUPS_VISIBILITY_ALL, $visibility(2));
    }

    /**
     * The repair deletes the bookings whose slot no longer exists, with their files, and no other.
     */
    public function test_repair_deletes_bookings_without_a_slot(): void {
        global $DB;
        $scheduler = $this->make_scheduler();
        $kept = $DB->count_records('scheduler_appointment');
        $orphan = $DB->insert_record('scheduler_appointment', (object) [
            'slotid' => 999999, 'studentid' => $this->students[0]->id, 'attended' => 0,
        ]);
        $file = get_file_storage()->create_file_from_string([
            'contextid' => $scheduler->get_context()->id, 'component' => 'mod_scheduler', 'filearea' => 'studentfiles',
            'itemid' => $orphan, 'filepath' => '/', 'filename' => 'cv.txt',
        ], 'cv');

        repair::queue_all();

        $this->assertFalse($DB->record_exists('scheduler_appointment', ['id' => $orphan]));
        $this->assertFalse($DB->record_exists('files', ['id' => $file->get_id()]));
        $this->assertSame($kept, $DB->count_records('scheduler_appointment'));
    }

    /**
     * No rule of the stylesheet pairs a fixed colour with whatever text or background the theme's colour mode gives:
     * every colour is read from the theme, with a fallback.
     */
    public function test_stylesheet_reads_its_colours_from_the_theme(): void {
        global $CFG;
        $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents($CFG->dirroot . '/mod/scheduler/styles.css'));
        preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $rules, PREG_SET_ORDER);
        $this->assertNotEmpty($rules);
        foreach ($rules as [, $selector, $body]) {
            $selector = trim($selector);
            foreach (array_filter(array_map('trim', explode(';', $body))) as $declaration) {
                [$property, $value] = array_map('trim', explode(':', $declaration, 2));
                if (in_array($property, ['color', 'background', 'background-color', 'border', 'border-color'], true)) {
                    $literal = preg_replace('~var\((?:[^()]|\([^()]*\))*\)~', '', $value);
                    $fixed = '~#[0-9a-f]{3,8}|rgb|\b(?:green|red|white|black|gr[ae]y)\b~i';
                    $this->assertDoesNotMatchRegularExpression($fixed, $literal, $selector);
                }
            }
            if (preg_match('~(?:^|;)\s*background(?:-color)?\s*:~', $body)) {
                $this->assertMatchesRegularExpression('~(?:^|;)\s*color\s*:~', $body, "$selector: background without colour");
            }
        }
        // The fallbacks of the times keep 4.5 to 1 on white.
        $this->assertStringContainsString('var(--bs-secondary-color, #595959)', $css);
    }
}
