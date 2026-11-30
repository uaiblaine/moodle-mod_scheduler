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
 * Tests of the student booking rules: who may book which slot, under the booking lock.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use mod_scheduler\local\booking;
use mod_scheduler\model\scheduler;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the student booking rules, entered through {@see booking::book()} and {@see booking::cancel()}.
 *
 * Fixture: an activity in separate groups mode. The student shares group A with $teacherin and
 * $otherstudent; $teacherout is only in group B. Both teachers hold the non-editing teacher role.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(booking::class)]
#[CoversClass(scheduler::class)]
final class booking_rules_test extends \advanced_testcase {
    /** @var \stdClass the course */
    private $course;
    /** @var int scheduler instance id */
    private $schedulerid;
    /** @var int the booking student */
    private $studentid;
    /** @var int another student of group A */
    private $otherstudentid;
    /** @var int teacher in group A */
    private $teacherin;
    /** @var int teacher only in group B */
    private $teacherout;
    /** @var \stdClass group A */
    private $groupa;
    /** @var \stdClass group B */
    private $groupb;
    /** @var int slot of $teacherin, one place */
    private $slotin;
    /** @var int slot of $teacherout, one place */
    private $slotout;

    /**
     * Build the course, the groups and two future slots.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->studentid = (int) $gen->create_and_enrol($this->course, 'student')->id;
        $this->otherstudentid = (int) $gen->create_and_enrol($this->course, 'student')->id;
        $this->teacherin = (int) $gen->create_and_enrol($this->course, 'teacher')->id;
        $this->teacherout = (int) $gen->create_and_enrol($this->course, 'teacher')->id;

        $this->groupa = $gen->create_group(['courseid' => $this->course->id]);
        $this->groupb = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->studentid]);
        $gen->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->otherstudentid]);
        $gen->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->teacherin]);
        $gen->create_group_member(['groupid' => $this->groupb->id, 'userid' => $this->teacherout]);

        $start = time() + DAYSECS;
        $scheduler = $gen->create_module('scheduler', ['course' => $this->course->id], [
            'groupmode' => SEPARATEGROUPS,
            'slottimes' => [$start, $start + HOURSECS],
            'slotteachers' => [$this->teacherin, $this->teacherout],
            'slotexclusivity' => [1, 1],
        ]);
        $this->schedulerid = (int) $scheduler->id;
        $this->slotin = (int) $DB->get_field(
            'scheduler_slots',
            'id',
            ['schedulerid' => $this->schedulerid, 'teacherid' => $this->teacherin]
        );
        $this->slotout = (int) $DB->get_field(
            'scheduler_slots',
            'id',
            ['schedulerid' => $this->schedulerid, 'teacherid' => $this->teacherout]
        );
    }

    /**
     * Book as a user, through the function both booking actions of the student page call.
     *
     * @param int $slotid
     * @param int $userid
     * @param int $groupid
     * @return string the error message shown to the student, empty when booked
     */
    private function book(int $slotid, int $userid, int $groupid = 0): string {
        $this->setUser($userid);
        return booking::book(scheduler::load_by_id($this->schedulerid), $slotid, $userid, $groupid);
    }

    /**
     * Book and expect a refusal.
     *
     * @param string $errorcode expected error code
     * @param int $slotid
     * @param int $userid
     * @param int $groupid
     */
    private function assert_book_refused(string $errorcode, int $slotid, int $userid, int $groupid = 0): void {
        try {
            $this->book($slotid, $userid, $groupid);
            $this->fail('The booking was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
    }

    /**
     * Number of appointments in a slot.
     *
     * @param int $slotid
     * @return int
     */
    private function count_appointments(int $slotid): int {
        global $DB;
        return $DB->count_records('scheduler_appointment', ['slotid' => $slotid]);
    }

    /**
     * The list and the predicate keep a teacher of another group out; the teacher of the student's group is in.
     */
    public function test_list_and_predicate_follow_the_group_mode(): void {
        $scheduler = scheduler::load_by_id($this->schedulerid);
        $listed = array_map(fn($slot) => (int) $slot->id, $scheduler->get_slots_available_to_student($this->studentid));

        $this->assertSame([$this->slotin], $listed);
        $this->assertTrue($scheduler->is_slot_available_to_student($scheduler->get_slot($this->slotin), $this->studentid));
        $this->assertFalse($scheduler->is_slot_available_to_student($scheduler->get_slot($this->slotout), $this->studentid));
    }

    /**
     * A student cannot book a teacher outside their groups by posting the slot id; the teacher of their group is booked.
     */
    public function test_booking_a_teacher_of_another_group_is_refused(): void {
        $this->assert_book_refused('nopermissions', $this->slotout, $this->studentid);
        $this->assertSame(0, $this->count_appointments($this->slotout));

        $this->assertSame('', $this->book($this->slotin, $this->studentid));
        $this->assertSame(1, $this->count_appointments($this->slotin));
    }

    /**
     * A slot hidden until later cannot be booked by its id.
     */
    public function test_booking_a_hidden_slot_is_refused(): void {
        global $DB;
        $DB->set_field('scheduler_slots', 'hideuntil', time() + HOURSECS, ['id' => $this->slotin]);

        $this->assert_book_refused('nopermissions', $this->slotin, $this->studentid);
        $this->assertSame(0, $this->count_appointments($this->slotin));

        $DB->set_field('scheduler_slots', 'hideuntil', 0, ['id' => $this->slotin]);
        $this->assertSame('', $this->book($this->slotin, $this->studentid));
        $this->assertSame(1, $this->count_appointments($this->slotin));
    }

    /**
     * In group mode a student who is in no group is offered no slot and books none; a student of group A books the
     * slot of group A's teacher.
     */
    public function test_student_in_no_group_books_nothing_in_group_mode(): void {
        $loner = (int) $this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $scheduler = scheduler::load_by_id($this->schedulerid);

        $this->assertSame([], $scheduler->get_slots_available_to_student($loner));
        $this->assert_book_refused('nopermissions', $this->slotin, $loner);
        $this->assertSame(0, $this->count_appointments($this->slotin));

        $this->assertSame('', $this->book($this->slotin, $this->studentid));
        $this->assertSame(1, $this->count_appointments($this->slotin));
    }

    /**
     * A booking cannot be cancelled once its slot is inside the guard time; before it, the same cancellation
     * removes the booking.
     */
    public function test_cancelling_inside_the_guard_time_is_refused(): void {
        global $DB;

        $this->assertSame('', $this->book($this->slotin, $this->studentid));
        $DB->set_field('scheduler', 'guardtime', 2 * DAYSECS, ['id' => $this->schedulerid]);

        try {
            booking::cancel(scheduler::load_by_id($this->schedulerid), $this->slotin, $this->studentid, 0);
            $this->fail('The booking was cancelled inside the guard time');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertSame(1, $this->count_appointments($this->slotin));

        $DB->set_field('scheduler', 'guardtime', 0, ['id' => $this->schedulerid]);
        $cancelled = booking::cancel(scheduler::load_by_id($this->schedulerid), $this->slotin, $this->studentid, 0);
        $this->assertCount(1, $cancelled);
        $this->assertSame(0, $this->count_appointments($this->slotin));
    }

    /**
     * A slot inside the guard time cannot be booked.
     */
    public function test_booking_inside_the_guard_time_is_refused(): void {
        global $DB;
        $DB->set_field('scheduler', 'guardtime', 2 * DAYSECS, ['id' => $this->schedulerid]);

        $this->assert_book_refused('nopermissions', $this->slotin, $this->studentid);
        $this->assertSame(0, $this->count_appointments($this->slotin));
    }

    /**
     * No booking after the activity's booking period has ended.
     */
    public function test_booking_after_the_booking_period_is_refused(): void {
        global $DB;
        $DB->set_field('scheduler', 'bookingend', time() - HOURSECS, ['id' => $this->schedulerid]);

        $this->assert_book_refused('bookingnotopen', $this->slotin, $this->studentid);
        $this->assertSame(0, $this->count_appointments($this->slotin));

        $DB->set_field('scheduler', 'bookingend', 0, ['id' => $this->schedulerid]);
        $this->assertSame('', $this->book($this->slotin, $this->studentid));
    }

    /**
     * Group booking: the group rule applies to the booking user, and the group must be one of theirs.
     */
    public function test_group_booking_follows_the_booking_users_groups(): void {
        global $DB;

        set_config('groupscheduling', 1, 'mod_scheduler');
        $DB->set_field('scheduler', 'bookingrouping', 0, ['id' => $this->schedulerid]);
        $DB->set_field('scheduler_slots', 'exclusivity', 0, ['schedulerid' => $this->schedulerid]);

        // Group B is not the student's group.
        $this->assert_book_refused('nopermissions', $this->slotin, $this->studentid, (int) $this->groupb->id);
        // Group A is, but the slot's teacher shares no group with the student.
        $this->assert_book_refused('nopermissions', $this->slotout, $this->studentid, (int) $this->groupa->id);
        $this->assertSame(0, $this->count_appointments($this->slotin));
        $this->assertSame(0, $this->count_appointments($this->slotout));

        $this->assertSame('', $this->book($this->slotin, $this->studentid, (int) $this->groupa->id));
        $booked = $DB->get_fieldset_select('scheduler_appointment', 'studentid', 'slotid = ?', [$this->slotin]);
        sort($booked);
        $expected = [$this->studentid, $this->otherstudentid];
        sort($expected);
        $this->assertEquals($expected, array_map('intval', $booked));
    }

    /**
     * The free places are read when the booking is written, not when the page was built.
     */
    public function test_capacity_is_read_again_at_booking_time(): void {
        global $DB;

        // The page loaded the activity while the slot was free.
        $this->setUser($this->studentid);
        $scheduler = scheduler::load_by_id($this->schedulerid);
        $slot = $scheduler->get_slot($this->slotin);
        $this->assertSame(1, $slot->count_remaining_appointments());

        // Another student takes the place before the post arrives.
        $DB->insert_record('scheduler_appointment', (object) [
            'slotid' => $this->slotin,
            'studentid' => $this->otherstudentid,
            'attended' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $message = booking::book($scheduler, $this->slotin, $this->studentid, 0);

        $this->assertSame(get_string('slot_is_just_in_use', 'scheduler'), $message);
        $this->assertSame(1, $this->count_appointments($this->slotin));
        $this->assertFalse($DB->record_exists('scheduler_appointment', ['studentid' => $this->studentid]));
    }

    /**
     * The booking limit is read again at booking time too.
     */
    public function test_booking_limit_is_read_again_at_booking_time(): void {
        global $DB;

        $this->setUser($this->studentid);
        $scheduler = scheduler::load_by_id($this->schedulerid);
        $this->assertSame(1, $scheduler->count_bookable_appointments($this->studentid, false));

        // A booking made from another session of the same student.
        $otherslot = $DB->insert_record('scheduler_slots', (object) [
            'schedulerid' => $this->schedulerid,
            'starttime' => time() + 2 * DAYSECS,
            'duration' => 10,
            'teacherid' => $this->teacherin,
            'exclusivity' => 1,
            'timemodified' => time(),
        ]);
        $DB->insert_record('scheduler_appointment', (object) [
            'slotid' => $otherslot,
            'studentid' => $this->studentid,
            'attended' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $message = booking::book($scheduler, $this->slotin, $this->studentid, 0);

        $this->assertSame(get_string('selectedtoomany', 'scheduler', 0), $message);
        $this->assertSame(0, $this->count_appointments($this->slotin));
    }

    /**
     * When the booking lock is held elsewhere, the booking is refused and nothing is written.
     */
    public function test_lock_timeout_refuses_and_writes_nothing(): void {
        global $CFG;

        require_once(__DIR__ . '/fixtures/booking_refusing_lock_factory.php');
        $default = $CFG->lock_factory ?? null;
        $CFG->lock_factory = '\\mod_scheduler\\booking_refusing_lock_factory';

        $this->assert_book_refused('bookinglocktimeout', $this->slotin, $this->studentid);
        $this->assertSame(0, $this->count_appointments($this->slotin));

        $CFG->lock_factory = $default;
        $this->assertSame('', $this->book($this->slotin, $this->studentid));
        $this->assertSame(1, $this->count_appointments($this->slotin));
    }

    /**
     * The booking form is not shown for a slot the student could not book.
     */
    public function test_booking_form_refuses_a_slot_outside_the_rules(): void {
        $this->setUser($this->studentid);
        $scheduler = scheduler::load_by_id($this->schedulerid);

        try {
            booking::require_slot_bookable($scheduler, $scheduler->get_slot($this->slotout), $this->studentid);
            $this->fail('The slot of another group was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }

        booking::require_slot_bookable($scheduler, $scheduler->get_slot($this->slotin), $this->studentid);
    }

    /**
     * An attended appointment cannot be cancelled by the student; an unattended one can.
     */
    public function test_cancelling_an_attended_appointment_is_refused(): void {
        global $DB;

        $this->assertSame('', $this->book($this->slotin, $this->studentid));
        $appid = (int) $DB->get_field('scheduler_appointment', 'id', ['slotid' => $this->slotin]);
        $DB->set_field('scheduler_appointment', 'attended', 1, ['id' => $appid]);

        try {
            booking::cancel(scheduler::load_by_id($this->schedulerid), $this->slotin, $this->studentid, 0);
            $this->fail('The attended appointment was cancelled');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('scheduler_appointment', ['id' => $appid]));

        $DB->set_field('scheduler_appointment', 'attended', 0, ['id' => $appid]);
        $cancelled = booking::cancel(scheduler::load_by_id($this->schedulerid), $this->slotin, $this->studentid, 0);
        $this->assertCount(1, $cancelled);
        $this->assertFalse($DB->record_exists('scheduler_appointment', ['id' => $appid]));
    }

    /**
     * A slot id of 0 filters to no slot, never to every slot; no filter (null) lists the bookable slots.
     */
    public function test_slot_id_zero_never_means_every_slot(): void {
        $scheduler = scheduler::load_by_id($this->schedulerid);

        $this->assertSame([], $scheduler->get_slots_available_to_student($this->studentid, false, 0));
        $this->assertCount(1, $scheduler->get_slots_available_to_student($this->studentid, false, null));
    }
}
