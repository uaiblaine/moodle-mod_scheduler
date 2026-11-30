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
 * Tests of the booking lock: booking, cancelling and editing a booking decide on what they read under it.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use mod_scheduler\local\booking;
use mod_scheduler\model\scheduler;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/fixtures/booking_spy_lock_factory.php');
require_once(__DIR__ . '/fixtures/booking_refusing_lock_factory.php');
require_once($CFG->dirroot . '/mod/scheduler/bookingform.php');

/**
 * Tests of the booking lock, entered through {@see booking::book()}, {@see booking::cancel()} and
 * {@see booking::update_booking()}, the functions the student page's actions call.
 *
 * The spy lock factory runs a callback when the lock is granted: a write made there is the write of a request
 * that held the lock just before, and the code under test must see it.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(booking::class)]
final class booking_lock_test extends \advanced_testcase {
    /** @var int scheduler instance id */
    private $schedulerid;
    /** @var int the student under test */
    private $studentid;
    /** @var int another student */
    private $otherstudentid;
    /** @var int the slot, one place */
    private $slotid;
    /** @var string|null the lock factory configured before the test */
    private $defaultfactory;

    /**
     * An activity with student notes and notifications, and one free future slot of a non-editing teacher.
     */
    protected function setUp(): void {
        global $CFG, $DB;

        parent::setUp();
        $this->resetAfterTest();
        $this->defaultfactory = $CFG->lock_factory ?? null;
        booking_spy_lock_factory::reset();

        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $this->studentid = (int) $gen->create_and_enrol($course, 'student')->id;
        $this->otherstudentid = (int) $gen->create_and_enrol($course, 'student')->id;
        $teacherid = (int) $gen->create_and_enrol($course, 'teacher')->id;

        $scheduler = $gen->create_module('scheduler', [
            'course' => $course->id,
            'usebookingform' => 1,
            'usestudentnotes' => 1,
            'allownotifications' => 1,
        ], [
            'slottimes' => [time() + DAYSECS],
            'slotteachers' => [$teacherid],
            'slotexclusivity' => [1],
        ]);
        $this->schedulerid = (int) $scheduler->id;
        $this->slotid = (int) $DB->get_field('scheduler_slots', 'id', ['schedulerid' => $this->schedulerid], MUST_EXIST);
        $this->setUser($this->studentid);
    }

    /**
     * Restore the lock factory.
     */
    protected function tearDown(): void {
        global $CFG;

        $CFG->lock_factory = $this->defaultfactory;
        booking_spy_lock_factory::reset();
        parent::tearDown();
    }

    /**
     * Use a lock factory class for the rest of the test.
     *
     * @param string $class
     */
    private function use_factory(string $class): void {
        global $CFG;
        $CFG->lock_factory = $class;
    }

    /**
     * The booking locks the spy recorded, leaving out other locks (course group creation).
     *
     * @return array
     */
    private function booking_lock_log(): array {
        return array_values(array_filter(
            booking_spy_lock_factory::$log,
            fn($entry) => str_starts_with($entry[1], 'booking_')
        ));
    }

    /**
     * The id of the student's appointment in the slot, or 0.
     *
     * @return int
     */
    private function appointment_id(): int {
        global $DB;
        return (int) $DB->get_field('scheduler_appointment', 'id', ['slotid' => $this->slotid, 'studentid' => $this->studentid]);
    }

    /**
     * Book the slot for the student with the default lock factory.
     *
     * @return int the appointment id
     */
    private function book_with_default_lock(): int {
        global $CFG;
        $CFG->lock_factory = $this->defaultfactory;
        $this->assertSame('', booking::book(scheduler::load_by_id($this->schedulerid), $this->slotid, $this->studentid, 0));
        return $this->appointment_id();
    }

    /**
     * Cancel and expect a refusal.
     *
     * @param string $errorcode
     */
    private function assert_cancel_refused(string $errorcode): void {
        try {
            booking::cancel(scheduler::load_by_id($this->schedulerid), $this->slotid, $this->studentid, 0);
            $this->fail('The cancellation was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
    }

    /**
     * Booking takes the activity's lock before it reads the slot, and releases it after the appointment is written.
     */
    public function test_book_holds_the_lock_from_the_read_to_the_write(): void {
        $resource = 'booking_' . $this->schedulerid;
        $atrelease = null;
        $this->use_factory('\\mod_scheduler\\booking_spy_lock_factory');
        booking_spy_lock_factory::$onrelease = function (string $key) use (&$atrelease, $resource) {
            if ($key === $resource) {
                $atrelease = $this->appointment_id();
            }
        };

        $this->assertSame('', booking::book(scheduler::load_by_id($this->schedulerid), $this->slotid, $this->studentid, 0));

        $this->assertSame([['get', $resource], ['release', $resource]], $this->booking_lock_log());
        $this->assertGreaterThan(0, $atrelease, 'The appointment was written while the lock was held');
    }

    /**
     * A place taken by another booking that held the lock just before is seen: the booking is refused.
     */
    public function test_book_decides_on_what_it_reads_under_the_lock(): void {
        global $DB;

        $this->use_factory('\\mod_scheduler\\booking_spy_lock_factory');
        booking_spy_lock_factory::$onacquire = function (string $resource) use ($DB) {
            if (str_starts_with($resource, 'booking_')) {
                $DB->insert_record('scheduler_appointment', (object) [
                    'slotid' => $this->slotid,
                    'studentid' => $this->otherstudentid,
                    'attended' => 0,
                    'timecreated' => time(),
                    'timemodified' => time(),
                ]);
            }
        };

        $message = booking::book(scheduler::load_by_id($this->schedulerid), $this->slotid, $this->studentid, 0);

        $this->assertSame(get_string('slot_is_just_in_use', 'scheduler'), $message);
        $this->assertSame(0, $this->appointment_id());
        $this->assertSame(1, $DB->count_records('scheduler_appointment', ['slotid' => $this->slotid]));
    }

    /**
     * Cancelling waits for the booking lock: while another request holds it, nothing is deleted.
     */
    public function test_cancel_is_refused_while_the_lock_is_held(): void {
        global $DB;

        $appid = $this->book_with_default_lock();
        $this->use_factory('\\mod_scheduler\\booking_refusing_lock_factory');
        $events = $this->redirectEvents();

        $this->assert_cancel_refused('bookinglocktimeout');
        $this->assertTrue($DB->record_exists('scheduler_appointment', ['id' => $appid]));
        $this->assertCount(0, $events->get_events());

        // Control: with the lock granted, the booking is cancelled.
        $this->use_factory('\\mod_scheduler\\booking_spy_lock_factory');
        $cancelled = booking::cancel(scheduler::load_by_id($this->schedulerid), $this->slotid, $this->studentid, 0);
        $this->assertCount(1, $cancelled);
        $this->assertFalse($DB->record_exists('scheduler_appointment', ['id' => $appid]));
        $resource = 'booking_' . $this->schedulerid;
        $this->assertSame([['get', $resource], ['release', $resource]], $this->booking_lock_log());
    }

    /**
     * Attendance marked before the lock is granted is seen: the cancellation is refused, nothing is sent.
     */
    public function test_cancel_reads_the_attended_flag_under_the_lock(): void {
        global $DB;

        $appid = $this->book_with_default_lock();
        $this->use_factory('\\mod_scheduler\\booking_spy_lock_factory');
        booking_spy_lock_factory::$onacquire = function (string $resource) use ($DB, $appid) {
            if (str_starts_with($resource, 'booking_')) {
                $DB->set_field('scheduler_appointment', 'attended', 1, ['id' => $appid]);
            }
        };
        $events = $this->redirectEvents();
        $messages = $this->redirectMessages();

        $this->assert_cancel_refused('nopermissions');

        $this->assertTrue($DB->record_exists('scheduler_appointment', ['id' => $appid]));
        $this->assertCount(0, $events->get_events());
        $this->assertSame(0, $messages->count());
    }

    /**
     * A booking cancelled by a request that held the lock just before is not cancelled twice: no second event
     * and no second notification.
     */
    public function test_cancel_of_a_booking_already_gone_sends_nothing(): void {
        global $DB;

        $appid = $this->book_with_default_lock();
        $this->use_factory('\\mod_scheduler\\booking_spy_lock_factory');
        booking_spy_lock_factory::$onacquire = function (string $resource) use ($DB, $appid) {
            if (str_starts_with($resource, 'booking_')) {
                $DB->delete_records('scheduler_appointment', ['id' => $appid]);
            }
        };
        $events = $this->redirectEvents();
        $messages = $this->redirectMessages();

        $cancelled = booking::cancel(scheduler::load_by_id($this->schedulerid), $this->slotid, $this->studentid, 0);

        $this->assertSame([], $cancelled);
        $removed = array_filter($events->get_events(), fn($e) => $e instanceof event\booking_removed);
        $this->assertCount(0, $removed);
        $this->assertSame(0, $messages->count());
        $this->assertNotEmpty($this->booking_lock_log(), 'The cancellation took the booking lock');
    }

    /**
     * An attended booking cannot be edited by the student: neither the form nor its save; an unattended one can.
     */
    public function test_editing_an_attended_booking_is_refused(): void {
        global $DB;

        $appid = $this->book_with_default_lock();
        $DB->set_field('scheduler_appointment', 'attended', 1, ['id' => $appid]);
        $scheduler = scheduler::load_by_id($this->schedulerid);

        try {
            booking::require_booking_editable($scheduler, $appid, $this->studentid);
            $this->fail('The edit form of an attended booking was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }

        $DB->set_field('scheduler_appointment', 'attended', 0, ['id' => $appid]);
        [$slot, $appointment] = booking::require_booking_editable($scheduler, $appid, $this->studentid);
        $this->assertSame($appid, (int) $appointment->id);
        $this->assertSame($this->slotid, (int) $slot->id);
    }

    /**
     * Another student's booking cannot be edited.
     */
    public function test_editing_another_students_booking_is_refused(): void {
        $appid = $this->book_with_default_lock();

        try {
            booking::require_booking_editable(scheduler::load_by_id($this->schedulerid), $appid, $this->otherstudentid);
            $this->fail('Another student\'s booking was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
    }

    /**
     * The save of an edit re-reads the booking under the lock: attendance marked meanwhile refuses it, the note
     * is unchanged; without it, the note is saved.
     */
    public function test_saving_an_edit_reads_the_attended_flag_under_the_lock(): void {
        global $DB;

        $appid = $this->book_with_default_lock();
        $scheduler = scheduler::load_by_id($this->schedulerid);
        [$slot] = booking::require_booking_editable($scheduler, $appid, $this->studentid);
        $mform = new \scheduler_booking_form($slot, new \moodle_url('/mod/scheduler/view.php'), true);
        $formdata = (object) ['studentnote_editor' => ['text' => 'Changed', 'format' => FORMAT_HTML]];

        $this->use_factory('\\mod_scheduler\\booking_spy_lock_factory');
        booking_spy_lock_factory::$onacquire = function (string $resource) use ($DB, $appid) {
            if (str_starts_with($resource, 'booking_')) {
                $DB->set_field('scheduler_appointment', 'attended', 1, ['id' => $appid]);
            }
        };

        try {
            booking::update_booking($scheduler, $appid, $this->studentid, $mform, $formdata);
            $this->fail('The edit of an attended booking was saved');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertNotSame('Changed', $DB->get_field('scheduler_appointment', 'studentnote', ['id' => $appid]));

        // Control: the same save while the booking is unattended.
        $DB->set_field('scheduler_appointment', 'attended', 0, ['id' => $appid]);
        booking_spy_lock_factory::$onacquire = null;
        booking::update_booking($scheduler, $appid, $this->studentid, $mform, $formdata);
        $this->assertSame('Changed', $DB->get_field('scheduler_appointment', 'studentnote', ['id' => $appid]));
    }

    /**
     * Load the teacher-side scripts the doors below are entered through.
     *
     * @return \stdClass the teacher who owns the slot
     */
    private function teacher_side(): \stdClass {
        global $CFG, $DB, $PAGE, $output, $USER;

        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/renderable.php');
        require_once($CFG->dirroot . '/mod/scheduler/slotforms.php');
        require_once($CFG->dirroot . '/mod/scheduler/appointmentforms.php');
        $scheduler = scheduler::load_by_id($this->schedulerid);
        $_POST['sesskey'] = sesskey();
        $action = '';
        $permissions = new \mod_scheduler\permission\scheduler_permissions($scheduler->get_context(), $USER->id);
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]);
        require_once($CFG->dirroot . '/mod/scheduler/teacherview.controller.php');
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]);
        $PAGE->set_context($scheduler->get_context());
        $output = $PAGE->get_renderer('mod_scheduler');

        return $DB->get_record('user', ['id' => $DB->get_field('scheduler_slots', 'teacherid', ['id' => $this->slotid])]);
    }

    /**
     * Run a teacher action through scheduler_teacher_action() as a user; an action ends in its redirect.
     *
     * @param \stdClass $user
     * @param string $action
     * @param array $params
     */
    private function act(\stdClass $user, string $action, array $params = []): void {
        $this->setUser($user);
        $_POST = $params + ['sesskey' => sesskey(), 'confirm' => 1];
        $scheduler = scheduler::load_by_id($this->schedulerid);
        $permissions = new \mod_scheduler\permission\scheduler_permissions($scheduler->get_context(), $user->id);
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]);
        try {
            \scheduler_teacher_action($action, $scheduler, $permissions, $viewurl);
        } catch (\moodle_exception $e) {
            if ($e->errorcode !== 'redirecterrordetected') {
                throw $e;
            }
        }
    }

    /**
     * The three results every writer door owes: refused while the lock is not granted with nothing written,
     * the lock held from before the write to after it, and accepted otherwise.
     *
     * @param callable $door performs the write
     * @param callable $state reads the one stored fact the door changes
     * @param mixed $before what the state is before the door runs
     */
    private function assert_door_takes_the_lock(callable $door, callable $state, $before): void {
        $this->assertEquals($before, $state());

        // Refused: the lock is held elsewhere, nothing is written.
        $this->use_factory('\\mod_scheduler\\booking_refusing_lock_factory');
        try {
            $door();
            $this->fail('The write was accepted without the lock');
        } catch (\moodle_exception $e) {
            $this->assertSame('bookinglocktimeout', $e->errorcode);
        }
        $this->assertEquals($before, $state());

        // Held across the write: the change is there when the lock is released, and the lock is taken once.
        $resource = 'booking_' . $this->schedulerid;
        $atrelease = null;
        $this->use_factory('\\mod_scheduler\\booking_spy_lock_factory');
        booking_spy_lock_factory::$onacquire = function (string $key) use ($state, $before) {
            if (str_starts_with($key, 'booking_')) {
                $this->assertEquals($before, $state(), 'Nothing is written before the lock is granted');
            }
        };
        booking_spy_lock_factory::$onrelease = function (string $key) use (&$atrelease, $state, $resource) {
            if ($key === $resource) {
                $atrelease = $state();
            }
        };
        $door();
        $this->assertSame([['get', $resource], ['release', $resource]], $this->booking_lock_log());
        $this->assertNotEquals($before, $atrelease, 'The write happened while the lock was held');
        $this->assertEquals($atrelease, $state());
    }

    /**
     * Marking attendance from the slot's list takes the lock.
     */
    public function test_saveseen_action_takes_the_lock(): void {
        global $DB;

        $appid = $this->book_with_default_lock();
        $teacher = $this->teacher_side();
        $this->assert_door_takes_the_lock(
            fn() => $this->act($teacher, 'saveseen', ['slotid' => $this->slotid, 'seen' => [$appid]]),
            fn() => (int) $DB->get_field('scheduler_appointment', 'attended', ['id' => $appid]),
            0
        );
    }

    /**
     * Revoking all appointments of a slot takes the lock once, and does not go through the student's cancel.
     */
    public function test_revokeall_action_takes_the_lock(): void {
        global $DB;

        $this->book_with_default_lock();
        $teacher = $this->teacher_side();
        $this->redirectMessages();
        $this->assert_door_takes_the_lock(
            fn() => $this->act($teacher, 'revokeall', ['slotid' => $this->slotid]),
            fn() => $DB->count_records('scheduler_appointment', ['slotid' => $this->slotid]),
            1
        );
    }

    /**
     * Marking a student as seen now, which creates an attended appointment, takes the lock.
     */
    public function test_markasseennow_action_takes_the_lock(): void {
        global $DB;

        $teacher = $this->teacher_side();
        $this->assert_door_takes_the_lock(
            fn() => $this->act($teacher, 'markasseennow', ['studentid' => $this->otherstudentid]),
            fn() => $DB->count_records('scheduler_appointment', ['studentid' => $this->otherstudentid, 'attended' => 1]),
            0
        );
    }

    /**
     * Deleting a slot with its appointments takes the lock.
     */
    public function test_deleteslot_action_takes_the_lock(): void {
        global $DB;

        $this->book_with_default_lock();
        $teacher = $this->teacher_side();
        $this->assert_door_takes_the_lock(
            fn() => $this->act($teacher, 'deleteslot', ['slotid' => $this->slotid]),
            fn() => $DB->count_records('scheduler_appointment', ['slotid' => $this->slotid]),
            1
        );
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $this->slotid]));
    }

    /**
     * L3b: making a slot single-student reads the bookings and writes the exclusivity under the lock; with the lock
     * refused nothing is written.
     */
    public function test_forbidgroup_action_takes_the_lock(): void {
        global $DB;

        $teacher = $this->teacher_side();
        $DB->set_field('scheduler_slots', 'exclusivity', 0, ['id' => $this->slotid]);
        $this->assert_door_takes_the_lock(
            fn() => $this->act($teacher, 'forbidgroup', ['slotid' => $this->slotid]),
            fn() => (int) $DB->get_field('scheduler_slots', 'exclusivity', ['id' => $this->slotid]),
            0
        );
    }

    /**
     * Deleting every slot of the activity takes the lock.
     */
    public function test_deleteall_action_takes_the_lock(): void {
        global $DB;

        $this->book_with_default_lock();
        $this->teacher_side();
        $this->assert_door_takes_the_lock(
            fn() => $this->act(get_admin(), 'deleteall'),
            fn() => $DB->count_records('scheduler_appointment', ['slotid' => $this->slotid]),
            1
        );
    }

    /**
     * The appointment form's save, which writes the attended flag, takes the lock.
     */
    public function test_save_appointment_data_takes_the_lock(): void {
        global $DB;

        $appid = $this->book_with_default_lock();
        $teacher = $this->teacher_side();
        $this->setUser($teacher);
        $scheduler = scheduler::load_by_id($this->schedulerid);
        [, $appointment] = $scheduler->get_slot_appointment($appid);
        $permissions = new \mod_scheduler\permission\scheduler_permissions($scheduler->get_context(), $teacher->id);
        $form = new \scheduler_editappointment_form(
            $appointment,
            new \moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]),
            $permissions,
            false
        );
        $this->assert_door_takes_the_lock(
            fn() => $form->save_appointment_data((object) ['attended' => 1], $appointment),
            fn() => (int) $DB->get_field('scheduler_appointment', 'attended', ['id' => $appid]),
            0
        );
    }

    /**
     * Form data that updates the slot's one appointment.
     *
     * @param int $appid
     * @param bool $attended
     * @param bool $delete
     * @return \stdClass
     */
    private function slot_form_data(int $appid, bool $attended, bool $delete): \stdClass {
        global $DB;

        $slot = $DB->get_record('scheduler_slots', ['id' => $this->slotid]);
        $editor = fn() => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()];
        return (object) [
            'starttime' => $slot->starttime,
            'duration' => $slot->duration,
            'exclusivityenable' => 1,
            'exclusivity' => 1,
            'teacherid' => $slot->teacherid,
            'appointmentlocation' => '',
            'visibility' => $slot->visibility,
            'meetingurl' => '',
            'hideuntil' => 0,
            'emaildate' => 0,
            'notes_editor' => $editor(),
            'bookinggroupid' => 0,
            'appointment_repeats' => 1,
            'deletestudent' => [$delete ? 1 : 0],
            'appointid' => [$appid],
            'studentid' => [$this->studentid],
            'attended' => $attended ? [0 => 1] : [],
            'grade' => [-1],
            'appointmentnote_editor' => [$editor()],
            'teachernote_editor' => [$editor()],
        ];
    }

    /**
     * The slot form's save, which marks appointments attended, takes the lock.
     */
    public function test_save_slot_attended_takes_the_lock(): void {
        global $DB;

        $appid = $this->book_with_default_lock();
        $teacher = $this->teacher_side();
        $this->setUser($teacher);
        $scheduler = scheduler::load_by_id($this->schedulerid);
        $form = new \scheduler_editslot_form(
            new \moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]),
            $scheduler,
            $scheduler->get_cm(),
            '',
            ['slotid' => $this->slotid]
        );
        $this->assert_door_takes_the_lock(
            fn() => $form->save_slot($this->slotid, $this->slot_form_data($appid, true, false)),
            fn() => (int) $DB->get_field('scheduler_appointment', 'attended', ['id' => $appid]),
            0
        );
    }

    /**
     * The slot form's save, which removes appointments, takes the lock.
     */
    public function test_save_slot_removal_takes_the_lock(): void {
        global $DB;

        $appid = $this->book_with_default_lock();
        $teacher = $this->teacher_side();
        $this->setUser($teacher);
        $scheduler = scheduler::load_by_id($this->schedulerid);
        $form = new \scheduler_editslot_form(
            new \moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]),
            $scheduler,
            $scheduler->get_cm(),
            '',
            ['slotid' => $this->slotid]
        );
        $this->assert_door_takes_the_lock(
            fn() => $form->save_slot($this->slotid, $this->slot_form_data($appid, false, true)),
            fn() => $DB->count_records('scheduler_appointment', ['id' => $appid]),
            1
        );
    }

    /**
     * A course reset that removes appointments takes the lock.
     */
    public function test_reset_userdata_takes_the_lock(): void {
        global $DB;

        $this->book_with_default_lock();
        $this->teacher_side();
        $course = $DB->get_field('scheduler', 'course', ['id' => $this->schedulerid]);
        $this->assert_door_takes_the_lock(
            fn() => scheduler_reset_userdata((object) ['courseid' => $course, 'reset_scheduler_appointments' => 1]),
            fn() => $DB->count_records('scheduler_appointment', ['slotid' => $this->slotid]),
            1
        );
    }

    /**
     * Every script that writes the attended flag or removes appointments takes the lock, listed from the tree.
     */
    public function test_every_teacher_side_writer_file_takes_the_lock(): void {
        global $CFG;

        $root = $CFG->dirroot . '/mod/scheduler/';
        foreach (['ajax.php', 'teacherview.controller.php', 'slotforms.php', 'appointmentforms.php', 'lib.php'] as $file) {
            $this->assertStringContainsString('booking::with_lock(', file_get_contents($root . $file), $file);
        }

        // A file that writes the flag or removes appointments is one of those, the student's own booking code, the
        // model, or renderable.php, whose assignments fill a display object.
        $writers = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($root));
            if ($file->getExtension() !== 'php' || preg_match('~^(tests|lang|db|amd|vendor)/~', $path)) {
                continue;
            }
            $writer = '/->attended\s*=[^=]|remove_appointment\(|delete_all_appointments\(/';
            if (preg_match($writer, file_get_contents($file->getPathname()))) {
                $writers[] = $path;
            }
        }
        sort($writers);
        $this->assertSame([
            'ajax.php',
            'appointmentforms.php',
            'classes/local/booking.php',
            'classes/model/appointment.php',
            'classes/model/scheduler.php',
            'classes/model/slot.php',
            'lib.php',
            'renderable.php',
            'slotforms.php',
            'teacherview.controller.php',
        ], $writers);
    }
}
