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
 * Tests of the teacher-side saves that meet a concurrent change, and of what the teacher screens show.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\scheduler_permissions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/booking_spy_lock_factory.php');

/**
 * Teacher-side saves that meet a change made while the form or the page was open, and what the teacher screens show.
 *
 * The booking lock stands in for the other request: {@see booking_spy_lock_factory} runs a callback at the moment the
 * lock is granted, which is where a booking that committed just before becomes visible.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\scheduler_editslot_form::class)]
#[CoversClass(\scheduler_editappointment_form::class)]
#[CoversClass(\mod_scheduler_renderer::class)]
#[CoversClass(\scheduler_export::class)]
#[CoversClass(\scheduler_grade_field::class)]
#[CoversClass(local\booking::class)]
#[CoversClass(local\teacher\rules::class)]
#[CoversClass(local\teacher\overview::class)]
#[CoversClass(local\teacher\session_size::class)]
#[CoversFunction('scheduler_action_doaddsession')]
#[CoversFunction('scheduler_action_delete_slots')]
#[CoversFunction('scheduler_teacher_action')]
#[CoversFunction('scheduler_teacher_save_slot')]
final class teacher_concurrent_changes_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler graded out of 100, with notifications */
    private $scheduler;
    /** @var \stdClass editing teacher */
    private $teacher;
    /** @var \stdClass[] three students */
    private $students = [];
    /** @var string|null the lock factory of the site */
    private $defaultfactory;

    /**
     * Load the teacher screens and create the course, its users and the activity.
     */
    protected function setUp(): void {
        global $CFG, $PAGE, $output;
        parent::setUp();
        $this->resetAfterTest();
        booking_spy_lock_factory::reset();
        $this->defaultfactory = $CFG->lock_factory ?? null;

        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/renderable.php');
        require_once($CFG->dirroot . '/mod/scheduler/slotforms.php');
        require_once($CFG->dirroot . '/mod/scheduler/appointmentforms.php');
        require_once($CFG->dirroot . '/mod/scheduler/exportlib.php');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        foreach (['Ana', 'Bia', 'Caio'] as $name) {
            $this->students[] = $gen->create_and_enrol($this->course, 'student', ['firstname' => $name, 'lastname' => 'Silva']);
        }
        $instance = $gen->create_module('scheduler', [
            'course' => $this->course->id,
            'grade' => 100,
            'usenotes' => 0,
            'allownotifications' => 1,
            'maxbookings' => 0,
        ]);
        $this->scheduler = scheduler::load_by_id($instance->id);
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $PAGE->set_context($this->scheduler->get_context());
        $output = $PAGE->get_renderer('mod_scheduler');

        $this->setUser($this->teacher);
        $this->load_controller();
    }

    /**
     * Forget the spy factory's callbacks.
     */
    protected function tearDown(): void {
        booking_spy_lock_factory::reset();
        parent::tearDown();
    }

    /**
     * Load teacherview.controller.php for its functions; the empty action performs nothing.
     */
    private function load_controller(): void {
        global $CFG, $USER;
        $_POST['sesskey'] = sesskey();
        $action = '';
        $scheduler = $this->scheduler;
        $permissions = new scheduler_permissions($scheduler->get_context(), $USER->id);
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]);
        require_once($CFG->dirroot . '/mod/scheduler/teacherview.controller.php');
    }

    /**
     * Run a callback once, when the booking lock is granted: what another request committed just before.
     *
     * @param callable $callback
     */
    private function when_the_lock_is_granted(callable $callback): void {
        global $CFG;
        $CFG->lock_factory = '\\mod_scheduler\\booking_spy_lock_factory';
        booking_spy_lock_factory::$onacquire = function (string $resource) use ($callback) {
            if (str_starts_with($resource, 'booking_')) {
                booking_spy_lock_factory::$onacquire = null;
                $callback();
            }
        };
    }

    /**
     * Create a slot of the teacher with bookings.
     *
     * @param \stdClass[] $students
     * @param int $exclusivity
     * @param int|null $starttime null for tomorrow
     * @param bool $attended
     * @return slot
     */
    private function make_slot(array $students, int $exclusivity = 0, ?int $starttime = null, bool $attended = false): slot {
        $slot = new slot($this->scheduler);
        $slot->teacherid = $this->teacher->id;
        $slot->starttime = $starttime ?? time() + DAYSECS;
        $slot->duration = 15;
        $slot->exclusivity = $exclusivity;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $this->scheduler->visibility;
        foreach ($students as $student) {
            $app = $slot->create_appointment();
            $app->studentid = $student->id;
            $app->attended = (int) $attended;
        }
        $slot->save();
        return $this->scheduler->get_slot($slot->id);
    }

    /**
     * Store a booking the way another request would have, without the model of this one.
     *
     * @param slot $slot
     * @param \stdClass $student
     * @return int the appointment id
     */
    private function book_elsewhere(slot $slot, \stdClass $student): int {
        global $DB;
        return $DB->insert_record('scheduler_appointment', (object) [
            'slotid' => $slot->id,
            'studentid' => $student->id,
            'attended' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * The students booked in a slot, in booking order.
     *
     * @param slot $slot
     * @return int[]
     */
    private static function booked(slot $slot): array {
        global $DB;
        return array_map(
            'intval',
            $DB->get_fieldset_select('scheduler_appointment', 'studentid', 'slotid = ? ORDER BY id', [$slot->id])
        );
    }

    /**
     * Slot form data with the given rows.
     *
     * @param slot $slot
     * @param array $rows each [appointment id or 0, student id, whether the removal box is ticked]
     * @param int $exclusivity
     * @return \stdClass
     */
    private function slot_data(slot $slot, array $rows, int $exclusivity = 1): \stdClass {
        return (object) [
            'starttime' => $slot->starttime,
            'duration' => $slot->duration,
            'exclusivityenable' => 1,
            'exclusivity' => $exclusivity,
            'teacherid' => $slot->teacherid,
            'appointmentlocation' => 'New room',
            'visibility' => $slot->visibility,
            'meetingurl' => '',
            'hideuntil' => 0,
            'emaildate' => 0,
            'notes_editor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()],
            'bookinggroupid' => 0,
            'appointment_repeats' => count($rows),
            'appointid' => array_column($rows, 0),
            'studentid' => array_column($rows, 1),
            'deletestudent' => array_map(fn($row) => (int) ($row[2] ?? 0), $rows),
            'grade' => array_fill(0, count($rows), -1),
        ];
    }

    /**
     * A slot form bound to a slot.
     *
     * @param slot $slot
     * @return \scheduler_editslot_form
     */
    private function slot_form(slot $slot): \scheduler_editslot_form {
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        return new \scheduler_editslot_form($url, $this->scheduler, $this->scheduler->get_cm(), '', ['slotid' => (int) $slot->id]);
    }

    /**
     * Assert that a call is refused with an error code.
     *
     * @param string $errorcode
     * @param callable $call
     */
    private function assert_refused(string $errorcode, callable $call): void {
        try {
            $call();
            $this->fail("Expected the '{$errorcode}' refusal");
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode, $e->getMessage());
        }
    }

    /**
     * Run a confirmed teacher action to its redirect.
     *
     * @param string $action
     * @param array $params
     */
    private function act(string $action, array $params = []): void {
        global $USER;
        $_POST = $params + ['sesskey' => sesskey(), 'confirm' => 1];
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $USER->id);
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $this->assert_refused(
            'redirecterrordetected',
            fn() => \scheduler_teacher_action($action, $this->scheduler, $permissions, $viewurl)
        );
    }

    /**
     * The recipients of the messages a call sends.
     *
     * @param callable $call
     * @return int[]
     */
    private function recipients(callable $call): array {
        $sink = $this->redirectMessages();
        $call();
        $ids = array_map(fn($message) => (int) $message->useridto, $sink->get_messages());
        $sink->close();
        sort($ids);
        return $ids;
    }

    /**
     * "No grade" is stored as no grade: the student's mean keeps to the graded appointment, and "Distribute" copies no -1.
     */
    public function test_no_grade_is_stored_as_null(): void {
        global $DB, $output;
        $first = $this->make_slot([$this->students[0]])->get_appointments()[0];
        $first->grade = 80;
        $first->save();
        $slot = $this->make_slot([$this->students[0], $this->students[1]]);
        [$second, $other] = $slot->get_appointments();
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $this->teacher->id);
        $save = function (int $grade) use ($second, $url, $permissions): void {
            [, $appointment] = $this->scheduler->get_slot_appointment($second->id);
            \scheduler_editappointment_form::mock_submit(['attended' => 1, 'grade' => $grade, 'distribute' => 1]);
            $form = new \scheduler_editappointment_form($appointment, $url, $permissions, true);
            $data = $form->get_data();
            $this->assertNotNull($data);
            $form->save_appointment_data($data, $appointment);
        };

        $save(-1);
        $stored = $DB->get_field('scheduler_appointment', 'grade', ['id' => $second->id], MUST_EXIST);
        $this->assertNull($stored);
        $this->assertNull($DB->get_field('scheduler_appointment', 'grade', ['id' => $other->id], MUST_EXIST));
        $this->assertSame(1, (int) $DB->get_field('scheduler_appointment', 'attended', ['id' => $second->id]));
        $this->assertEquals(80, $this->scheduler->get_user_grade($this->students[0]->id));
        $this->assertSame(get_string('nograde'), $output->format_grade($this->scheduler, $stored));

        // Control: a grade, zero included, is stored and distributed.
        $save(0);
        $this->assertSame('0', (string) $DB->get_field('scheduler_appointment', 'grade', ['id' => $second->id]));
        $this->assertSame('0', (string) $DB->get_field('scheduler_appointment', 'grade', ['id' => $other->id]));
        $this->assertEquals(40, $this->scheduler->get_user_grade($this->students[0]->id));
    }

    /**
     * The slot form refuses a new student when the last place went to somebody else meanwhile, writing nothing; with a
     * place left, the same request is saved.
     */
    public function test_slot_form_does_not_overbook(): void {
        global $DB;
        $slot = $this->make_slot([], 1);
        $form = $this->slot_form($slot);
        $data = $this->slot_data($slot, [[0, (int) $this->students[1]->id]]);
        $this->when_the_lock_is_granted(fn() => $this->book_elsewhere($slot, $this->students[2]));

        $this->assert_refused('slotchangedsinceopened', fn() => $form->save_slot((int) $slot->id, $data));
        $this->assertSame([(int) $this->students[2]->id], self::booked($slot));
        $this->assertSame('', $DB->get_field('scheduler_slots', 'appointmentlocation', ['id' => $slot->id]));

        // Control: two places hold both.
        $data->exclusivity = 2;
        $form->save_slot((int) $slot->id, $data);
        $this->assertSame([(int) $this->students[2]->id, (int) $this->students[1]->id], self::booked($slot));
    }

    /**
     * The slot form refuses a student who booked the slot meanwhile, whatever places are left.
     */
    public function test_slot_form_does_not_book_a_student_twice(): void {
        $slot = $this->make_slot([], 5);
        $form = $this->slot_form($slot);
        $data = $this->slot_data($slot, [[0, (int) $this->students[1]->id]], 5);
        $this->when_the_lock_is_granted(fn() => $this->book_elsewhere($slot, $this->students[1]));

        $this->assert_refused('slotchangedsinceopened', fn() => $form->save_slot((int) $slot->id, $data));
        $this->assertSame([(int) $this->students[1]->id], self::booked($slot));

        // Control: another student is booked by the same request.
        $data->studentid = [(int) $this->students[0]->id];
        $form->save_slot((int) $slot->id, $data);
        $this->assertSame([(int) $this->students[1]->id, (int) $this->students[0]->id], self::booked($slot));
    }

    /**
     * A slot already over its limit stays editable while nobody is added, and a place freed by the same request is free.
     */
    public function test_slot_over_its_limit_stays_editable(): void {
        global $DB;
        $slot = $this->make_slot([$this->students[0], $this->students[1]], 1);
        [$app0, $app1] = $slot->get_appointments();
        $rows = [[(int) $app0->id, (int) $this->students[0]->id], [(int) $app1->id, (int) $this->students[1]->id]];
        $this->slot_form($slot)->save_slot((int) $slot->id, $this->slot_data($slot, $rows, 1));
        $this->assertSame('New room', $DB->get_field('scheduler_slots', 'appointmentlocation', ['id' => $slot->id]));

        $rows[0][2] = 1;
        $rows[1][2] = 1;
        $rows[] = [0, (int) $this->students[2]->id];
        $this->slot_form($slot)->save_slot((int) $slot->id, $this->slot_data($slot, $rows, 1));
        $this->assertSame([(int) $this->students[2]->id], self::booked($slot));
    }

    /**
     * The screens keep the teacher on the form, with the reason, when the slot changed; a save that works returns the slot.
     */
    public function test_slot_screen_reports_a_slot_that_changed(): void {
        $slot = $this->make_slot([$this->students[2]], 1);
        $app = $slot->get_appointments()[0];
        $rows = [[(int) $app->id, (int) $this->students[2]->id], [0, (int) $this->students[1]->id]];
        \core\notification::fetch();

        $result = \scheduler_teacher_save_slot($this->slot_form($slot), (int) $slot->id, $this->slot_data($slot, $rows, 1));
        $this->assertNull($result);
        $notifications = \core\notification::fetch();
        $this->assertCount(1, $notifications);
        $this->assertSame(get_string('slotchangedsinceopened', 'scheduler'), $notifications[0]->get_message());

        // Control: with a second place the slot is saved and nothing is reported.
        $result = \scheduler_teacher_save_slot($this->slot_form($slot), (int) $slot->id, $this->slot_data($slot, $rows, 2));
        $this->assertInstanceOf(slot::class, $result);
        $this->assertSame([], \core\notification::fetch());

        // Every screen that saves the form goes through it.
        global $CFG;
        $source = file_get_contents($CFG->dirroot . '/mod/scheduler/teacherview.php');
        $this->assertSame(2, substr_count($source, 'scheduler_teacher_save_slot($mform'));
        $this->assertStringNotContainsString('->save_slot(', $source);
    }

    /**
     * A booking cancelled while the form was open: its row is refused as a change, and ignored once the teacher ticks its
     * removal; an appointment of another slot stays an invalid record.
     */
    public function test_slot_form_row_of_a_cancelled_booking(): void {
        $slot = $this->make_slot([$this->students[0], $this->students[1]], 5);
        [$app0, $app1] = $slot->get_appointments();
        $rows = [[(int) $app0->id, (int) $this->students[0]->id], [(int) $app1->id, (int) $this->students[1]->id]];
        $this->scheduler->delete_appointment($app0->id);

        $this->assert_refused(
            'slotchangedsinceopened',
            fn() => $this->slot_form($slot)->save_slot((int) $slot->id, $this->slot_data($slot, $rows, 5))
        );

        $rows[0][2] = 1;
        $this->slot_form($slot)->save_slot((int) $slot->id, $this->slot_data($slot, $rows, 5));
        $this->assertSame([(int) $this->students[1]->id], self::booked($slot));

        $foreign = $this->make_slot([$this->students[2]])->get_appointments()[0];
        $rows = [[(int) $foreign->id, (int) $this->students[2]->id, 1]];
        $this->assert_refused(
            'invalidrecord',
            fn() => $this->slot_form($slot)->save_slot((int) $slot->id, $this->slot_data($slot, $rows, 5))
        );
    }

    /**
     * Two students booked while the form was open: the posted form is rebuilt on its own rows instead of dying on the
     * rows it does not have, and each row keeps the booking it was posted with.
     */
    public function test_slot_form_with_more_bookings_than_rows(): void {
        $slot = $this->make_slot([$this->students[0]], 10);
        $app0 = $slot->get_appointments()[0];
        \scheduler_editslot_form::mock_submit([
            'appointment_repeats' => 2,
            'appointid' => [0 => $app0->id, 1 => 0],
            'studentid' => [0 => $this->students[0]->id, 1 => 0],
        ]);
        $this->book_elsewhere($slot, $this->students[1]);
        $this->book_elsewhere($slot, $this->students[2]);
        $slot = $this->scheduler->get_slot($slot->id);

        $data = $this->slot_form($slot)->prepare_formdata($slot);

        $this->assertEquals([0 => $app0->id], $data->appointid);
        $this->assertEquals([0 => $this->students[0]->id], $data->studentid);

        // Control: the same slot opened now has a row for every booking.
        $_POST = [];
        $form = $this->slot_form($slot);
        $this->assertCount(3, $form->prepare_formdata($slot)->appointid);

        // Bookings that land between the count of the rows and the reading of the slot get no row either.
        $form = $this->slot_form($slot);
        foreach (range(1, 2) as $i) {
            $this->book_elsewhere($slot, $this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        }
        $this->assertCount(4, $form->prepare_formdata($this->scheduler->get_slot($slot->id))->appointid);
    }

    /**
     * Rows are matched by appointment, not by position: with the first booking gone, the second keeps its own row.
     */
    public function test_slot_form_rows_follow_the_posted_appointments(): void {
        $slot = $this->make_slot([$this->students[0], $this->students[1]], 10);
        [$app0, $app1] = $slot->get_appointments();
        \scheduler_editslot_form::mock_submit([
            'appointment_repeats' => 3,
            'appointid' => [0 => $app0->id, 1 => $app1->id, 2 => 0],
            'studentid' => [0 => $this->students[0]->id, 1 => $this->students[1]->id, 2 => 0],
        ]);
        $this->scheduler->delete_appointment($app0->id);
        $slot = $this->scheduler->get_slot($slot->id);

        $data = $this->slot_form($slot)->prepare_formdata($slot);

        $this->assertEquals([1 => $app1->id], $data->appointid);
        $this->assertEquals([1 => $this->students[1]->id], $data->studentid);
    }

    /**
     * "Delete unused slots" keeps a slot booked after the list was read.
     *
     * @param string $action
     */
    #[DataProvider('unused_actions')]
    public function test_delete_unused_keeps_a_slot_booked_meanwhile(string $action): void {
        global $DB;
        $booked = $this->make_slot([]);
        $empty = $this->make_slot([]);
        $this->when_the_lock_is_granted(fn() => $this->book_elsewhere($booked, $this->students[0]));

        $this->act($action);

        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $booked->id]));
        $this->assertSame([(int) $this->students[0]->id], self::booked($booked));
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $empty->id]));
        $messages = array_map(fn($n) => $n->get_message(), \core\notification::fetch());
        $this->assertContains(get_string('slotsnotdeleted', 'scheduler', 1), $messages);
    }

    /**
     * The two actions that delete only unused slots.
     *
     * @return array
     */
    public static function unused_actions(): array {
        return ['own' => ['deleteunused'], 'all teachers' => ['deleteallunused']];
    }

    /**
     * Deleting a slot takes a booking made after the page checked it, and a slot already gone does not stop the others.
     */
    public function test_delete_slot_leaves_no_appointment_behind(): void {
        global $DB;
        $slot = $this->make_slot([]);
        $gone = $this->make_slot([]);
        $last = $this->make_slot([]);
        $this->when_the_lock_is_granted(function () use ($slot, $gone, $DB) {
            $this->book_elsewhere($slot, $this->students[0]);
            $DB->delete_records('scheduler_slots', ['id' => $gone->id]);
        });

        $sink = $this->redirectMessages();
        $this->act('deleteslots', ['items' => "{$slot->id},{$gone->id},{$last->id}"]);
        $sink->close();

        $this->assertSame(0, $DB->count_records('scheduler_slots', ['schedulerid' => $this->scheduler->id]));
        $this->assertSame(0, $DB->count_records('scheduler_appointment'));
    }

    /**
     * A slot given to another teacher after the page checked it is kept from a teacher who may delete only their own.
     */
    public function test_delete_checks_the_slot_again_under_the_lock(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $editor = $this->teacher;
        $this->teacher = $gen->create_and_enrol($this->course, 'teacher');
        $given = $this->make_slot([]);
        $own = $this->make_slot([]);
        $this->setUser($this->teacher);
        $this->when_the_lock_is_granted(
            fn() => $DB->set_field('scheduler_slots', 'teacherid', $editor->id, ['id' => $given->id])
        );

        $this->act('deleteonlymine');

        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $given->id]));
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $own->id]));
    }

    /**
     * The appointment form writes over the appointment as it is under the lock: a note the student saved meanwhile stays.
     */
    public function test_appointment_form_keeps_a_student_note_saved_meanwhile(): void {
        global $DB;
        $app = $this->make_slot([$this->students[0]])->get_appointments()[0];
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $this->teacher->id);
        [, $appointment] = $this->scheduler->get_slot_appointment($app->id);
        $form = new \scheduler_editappointment_form($appointment, $url, $permissions, false);
        $this->when_the_lock_is_granted(
            fn() => $DB->set_field('scheduler_appointment', 'studentnote', 'I bring the draft', ['id' => $app->id])
        );

        $form->save_appointment_data((object) ['attended' => 1, 'grade' => 70], $appointment);

        $row = $DB->get_record('scheduler_appointment', ['id' => $app->id], '*', MUST_EXIST);
        $this->assertSame('I bring the draft', $row->studentnote);
        $this->assertSame(1, (int) $row->attended);
        $this->assertSame(70, (int) $row->grade);
    }

    /**
     * Every deletion of booked slots tells the students whose appointment is still ahead: not one attended or past, nor
     * one whose enrolment ended, and nobody while the activity sends no notifications.
     *
     * @param string $action
     */
    #[DataProvider('booked_slot_deletions')]
    public function test_deleting_a_booked_slot_tells_the_students(string $action): void {
        global $DB;
        $params = function (): array {
            $slots = [
                $this->make_slot([$this->students[0], $this->students[2]]),
                $this->make_slot([$this->students[1]], 0, time() - DAYSECS),
                $this->make_slot([$this->students[1]], 0, null, true),
            ];
            return ['slotid' => $slots[0]->id, 'items' => implode(',', array_map(fn($slot) => $slot->id, $slots))];
        };
        $enrol = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($enrol, $this->students[2]->id, ENROL_USER_SUSPENDED);

        $posted = $params();
        $this->assertSame([(int) $this->students[0]->id], $this->recipients(fn() => $this->act($action, $posted)));
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $posted['slotid']]));

        $this->scheduler->allownotifications = 0;
        $posted = $params();
        $this->assertSame([], $this->recipients(fn() => $this->act($action, $posted)));
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $posted['slotid']]));
    }

    /**
     * The actions that delete booked slots.
     *
     * @return array
     */
    public static function booked_slot_deletions(): array {
        return [
            'one slot' => ['deleteslot'],
            'selected slots' => ['deleteslots'],
            'all slots' => ['deleteall'],
            'own slots' => ['deleteonlymine'],
        ];
    }

    /**
     * Removing a student in the slot form tells that student, naming the time they knew; the others hear nothing.
     */
    public function test_removing_a_student_in_the_slot_form_tells_them(): void {
        $slot = $this->make_slot([$this->students[0], $this->students[1]], 5);
        [$app0, $app1] = $slot->get_appointments();
        $rows = [[(int) $app0->id, (int) $this->students[0]->id, 1], [(int) $app1->id, (int) $this->students[1]->id]];
        $data = $this->slot_data($slot, $rows, 5);
        $known = userdate($slot->starttime, get_string('strftimedate'));
        $data->starttime = $slot->starttime + 40 * DAYSECS;

        $sink = $this->redirectMessages();
        $this->slot_form($slot)->save_slot((int) $slot->id, $data);
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertCount(1, $messages);
        $message = reset($messages);
        $this->assertSame((int) $this->students[0]->id, (int) $message->useridto);
        $this->assertStringContainsString($known, $message->fullmessage);
        $this->assertSame([(int) $this->students[1]->id], self::booked($slot));
    }

    /**
     * The confirmation of a deletion says how many bookings go with the slots, and says nothing when there are none.
     */
    public function test_confirmation_names_the_bookings(): void {
        $slot = $this->make_slot([$this->students[0], $this->students[1]]);
        $empty = $this->make_slot([]);
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $this->teacher->id);
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $page = function (string $action, array $params) use ($permissions, $viewurl): string {
            $_POST = $params;
            return \scheduler_teacher_action($action, $this->scheduler, $permissions, $viewurl);
        };
        $warning = get_string('confirmdelete-bookings', 'scheduler', 2);

        $this->assertStringContainsString($warning, $page('deleteslot', ['slotid' => $slot->id]));
        $this->assertStringContainsString($warning, $page('deleteslots', ['items' => "{$slot->id},{$empty->id}"]));
        $this->assertStringContainsString($warning, $page('deleteall', []));
        $this->assertStringContainsString($warning, $page('deleteonlymine', []));
        $none = get_string('confirmdelete-bookings', 'scheduler', 0);
        foreach (['deleteslot' => ['slotid' => $empty->id], 'deleteunused' => []] as $action => $params) {
            $html = $page($action, $params);
            $this->assertStringNotContainsString($warning, $html);
            $this->assertStringNotContainsString($none, $html);
        }
    }

    /**
     * Form data of "Add repeated slots", from Monday to Friday unless the fields say otherwise.
     *
     * @param int[] $from year, month, day
     * @param int[] $to year, month, day
     * @param array $fields fields that replace the defaults
     * @return \stdClass
     */
    private function session_data(array $from, array $to, array $fields): \stdClass {
        $data = (object) ($fields + [
            'rangestart' => make_timestamp(...$from),
            'rangeend' => make_timestamp(...$to),
            'starthour' => 9,
            'startminute' => 0,
            'endhour' => 12,
            'endminute' => 0,
            'divide' => 1,
            'duration' => 60,
            'break' => 0,
            'forcewhenoverlap' => 0,
            'teacherid' => $this->teacher->id,
            'appointmentlocation' => '',
            'visibility' => $this->scheduler->visibility,
            'meetingurl' => '',
            'exclusivityenable' => 1,
            'exclusivity' => 1,
            'hideuntilrel' => 0,
            'emaildaterel' => -1,
            'notes_editor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()],
        ]);
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $data->$day ??= (int) !in_array($day, ['saturday', 'sunday']);
        }
        return $data;
    }

    /**
     * A session across a change of the clocks has slots on every chosen day of the range, at the chosen hour, and the
     * limit counts the same number.
     *
     * @param int[] $from
     * @param int[] $to
     * @param int[] $hours start and end hour
     * @param string[] $expected the days, as Y-m-d H:i of each day's first slot
     * @param int $sunday whether Sunday, the day the clocks change, is chosen too
     */
    #[DataProvider('clock_changes')]
    public function test_session_across_a_clock_change(
        array $from,
        array $to,
        array $hours,
        array $expected,
        int $sunday = 0
    ): void {
        global $DB;
        $this->setTimezone('Europe/Lisbon', 'Europe/Lisbon');
        $data = $this->session_data($from, $to, [
            'starthour' => $hours[0],
            'endhour' => $hours[1],
            'endminute' => $hours[2] ?? 0,
            'duration' => ($hours[1] - $hours[0]) * 60 + ($hours[2] ?? 0),
            'sunday' => $sunday,
        ]);
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $this->assert_refused(
            'redirecterrordetected',
            fn() => scheduler_action_doaddsession($this->scheduler, $data, $url)
        );

        $starts = $DB->get_fieldset_select('scheduler_slots', 'starttime', '1 = 1 ORDER BY starttime');
        $this->assertSame($expected, array_map(fn($start) => userdate($start, '%Y-%m-%d %H:%M', 99, false), $starts));
        $this->assertSame(count($expected), local\teacher\session_size::count_slots($data));
    }

    /**
     * Ranges across the changes of the clocks in Lisbon in 2027 (28 March and 31 October).
     *
     * @return array
     */
    public static function clock_changes(): array {
        $days = fn(array $dates, string $hour) => array_map(fn($date) => "2027-$date $hour", $dates);
        return [
            'the last day of a spring range' => [
                [2027, 3, 25], [2027, 3, 30], [9, 12],
                $days(['03-25', '03-26', '03-29', '03-30'], '09:00'),
            ],
            'a late session in spring' => [
                [2027, 3, 25], [2027, 3, 30], [23, 23, 55],
                $days(['03-25', '03-26', '03-29', '03-30'], '23:00'),
            ],
            'a midnight session in autumn' => [
                [2027, 10, 28], [2027, 11, 2], [0, 1],
                $days(['10-28', '10-29', '11-01', '11-02'], '00:00'),
            ],
            // Midnight and 25 hours: a walk by 24 hours stays on this Sunday twice.
            'the day of 25 hours itself' => [
                [2027, 10, 29], [2027, 11, 1], [9, 12],
                $days(['10-29', '10-31', '11-01'], '09:00'),
                1,
            ],
            'one day only' => [[2027, 3, 26], [2027, 3, 26], [9, 12], $days(['03-26'], '09:00')],
        ];
    }

    /**
     * "Display from" and the reminder count calendar days back from the slot, at the same hour on either side of a change.
     */
    public function test_session_relative_dates_across_a_clock_change(): void {
        global $DB;
        $this->setTimezone('Europe/Lisbon', 'Europe/Lisbon');
        $data = $this->session_data([2027, 3, 29], [2027, 3, 29], ['hideuntilrel' => WEEKSECS, 'emaildaterel' => 2 * DAYSECS]);
        $data->duration = 180;
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $this->assert_refused(
            'redirecterrordetected',
            fn() => scheduler_action_doaddsession($this->scheduler, $data, $url)
        );
        $slot = $DB->get_record('scheduler_slots', ['schedulerid' => $this->scheduler->id], '*', MUST_EXIST);
        $this->assertSame('2027-03-22 06:00', userdate($slot->hideuntil, '%Y-%m-%d %H:%M', 99, false));
        $this->assertSame('2027-03-27 00:00', userdate($slot->emaildate, '%Y-%m-%d %H:%M', 99, false));
    }

    /**
     * A viewer of every teacher's bookings whose role lacks moodle/grade:viewhidden.
     *
     * @param string[] $capabilities further capabilities of the role
     * @return \stdClass
     */
    private function make_observer(array $capabilities = []): \stdClass {
        $gen = $this->getDataGenerator();
        $roleid = $gen->create_role(['shortname' => 'schedobserver']);
        $context = \context_system::instance()->id;
        foreach (array_merge(['mod/scheduler:canseeotherteachersbooking'], $capabilities) as $capability) {
            assign_capability($capability, CAP_ALLOW, $roleid, $context);
        }
        accesslib_clear_all_caches_for_unit_testing();
        return $gen->create_and_enrol($this->course, 'schedobserver');
    }

    /**
     * Hide or show the activity's grade item.
     *
     * @param bool $hidden
     */
    private function hide_grades(bool $hidden): void {
        \grade_item::fetch(['itemmodule' => 'scheduler', 'iteminstance' => $this->scheduler->id])->set_hidden((int) $hidden, true);
    }

    /**
     * One of the teacher pages as a user sees it, included the way view.php does.
     *
     * @param \stdClass $user
     * @param string $script
     * @param array $get request parameters
     * @return string
     */
    private function render_page(\stdClass $user, string $script, array $get = []): string {
        global $CFG, $DB, $PAGE, $OUTPUT, $USER, $COURSE, $SESSION;
        $this->setUser($user);
        $_GET = $get;
        $_POST = [];
        $scheduler = scheduler::load_by_id($this->scheduler->id);
        $cm = $scheduler->get_cm();
        $course = $DB->get_record('course', ['id' => $cm->course]);
        $COURSE = $course;
        $context = $scheduler->get_context();
        $permissions = new scheduler_permissions($context, $USER->id);
        $PAGE = new \moodle_page();
        $GLOBALS['PAGE'] = $PAGE;
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $cm->id]);
        $PAGE->set_context($context);
        $output = $PAGE->get_renderer('mod_scheduler');
        $GLOBALS['output'] = $output;
        $action = 'view';
        $subaction = '';
        $offset = 0;
        $subpage = $get['subpage'] ?? 'allappointments';
        // A page that ends in exit would end the test run: its copy without that line is included.
        $source = file_get_contents($CFG->dirroot . '/mod/scheduler/' . $script);
        $copy = make_request_directory() . '/' . $script;
        $source = preg_replace('/^exit;$/m', '', $source);
        // Nor may the function a page declares be declared twice.
        file_put_contents($copy, str_replace('scheduler_print_schedulebox', 'schedulebox_' . random_string(8), $source));
        ob_start();
        include($copy);
        return ob_get_clean();
    }

    /**
     * Build an export with the given fields and return the canvas' HTML.
     *
     * @param \stdClass $user
     * @return string
     */
    private function export_grades(\stdClass $user): string {
        global $PAGE;
        $this->setUser($user);
        $scheduler = scheduler::load_by_id($this->scheduler->id);
        $fields = array_filter(
            scheduler_get_export_fields($scheduler),
            fn($field) => in_array($field->get_id(), ['studentfullname', 'grade'], true)
        );
        $output = $PAGE->get_renderer('mod_scheduler');
        foreach ($fields as $field) {
            $field->set_renderer($output);
        }
        $canvas = new \scheduler_html_canvas();
        (new \scheduler_export($canvas))->build($scheduler, $fields, 'onelineperappointment', 0, null, 0, false, false);
        return $canvas->as_html(0, false);
    }

    /**
     * A grade hidden in the gradebook reaches none of the four teacher-side outputs of a viewer without
     * moodle/grade:viewhidden, who sees "No grade" nowhere either; shown again, the same viewer reads it.
     */
    #[RunInSeparateProcess]
    public function test_hidden_grade_on_the_teacher_screens(): void {
        $slot = $this->make_slot([$this->students[0], $this->students[1]], 5);
        foreach ($slot->get_appointments() as $app) {
            $app->grade = 83;
            $app->save();
        }
        $appid = $slot->get_appointments()[0]->id;
        $observer = $this->make_observer(['mod/scheduler:seeoverviewoutsideactivity']);
        $context = $this->scheduler->get_context();
        $this->assertFalse(has_capability('moodle/grade:viewhidden', $context, $observer));
        $this->assertTrue(has_capability('moodle/grade:viewhidden', $context, $this->teacher));
        $outputs = [
            'slot list' => fn($user) => $this->render_page($user, 'teacherview.php'),
            'other students' => fn($user) => $this->render_page(
                $user,
                'viewstudent.php',
                ['appointmentid' => $appid, 'subpage' => 'otherstudents']
            ),
            'date list' => fn($user) => $this->render_page($user, 'datelist.php', ['teacherid' => $this->teacher->id]),
            'export' => fn($user) => $this->export_grades($user),
        ];

        $this->hide_grades(true);
        foreach ($outputs as $name => $render) {
            $html = $render($observer);
            $this->assertStringContainsString('Ana Silva', $html, $name);
            $this->assertStringNotContainsString('83/100', $html, $name);
            $this->assertStringNotContainsString(get_string('nograde'), $html, $name);
            // The teacher, who may see hidden grades, keeps it.
            if ($name !== 'date list') {
                $this->assertStringContainsString('83/100', $render($this->teacher), $name);
            }
        }

        $this->hide_grades(false);
        foreach ($outputs as $name => $render) {
            $this->assertStringContainsString('83/100', $render($observer), $name);
        }
    }

    /**
     * A viewer who may edit a grade keeps seeing it while it is hidden, as the edit form shows it.
     */
    public function test_hidden_grade_stays_with_who_may_edit_it(): void {
        $app = $this->make_slot([$this->students[0]])->get_appointments()[0];
        $app->grade = 83;
        $app->save();
        $observer = $this->make_observer();
        $this->hide_grades(true);
        $this->setUser($observer);
        $this->assertFalse(local\teacher\rules::for_current_user($this->scheduler)->can_view_grade($app));

        $roleid = $GLOBALS['DB']->get_field('role', 'id', ['shortname' => 'schedobserver']);
        assign_capability('mod/scheduler:editallgrades', CAP_ALLOW, $roleid, \context_system::instance()->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse(has_capability('moodle/grade:viewhidden', $this->scheduler->get_context()));
        $this->assertTrue(local\teacher\rules::for_current_user($this->scheduler)->can_view_grade($app));
    }

    /**
     * Sorting the date list by grade does not order the rows by a grade the viewer may not see.
     */
    public function test_date_list_is_not_sorted_by_a_hidden_grade(): void {
        $slot = $this->make_slot($this->students, 5);
        $grades = [10, 90, 50];
        foreach ($slot->get_appointments() as $app) {
            $app->grade = array_shift($grades);
            $app->save();
        }
        $observer = $this->make_observer();
        $this->setUser($observer);
        $order = function (): array {
            $scheduler = scheduler::load_by_id($this->scheduler->id);
            $rows = local\teacher\overview::get_rows(
                $scheduler,
                'activity',
                (int) $this->teacher->id,
                'grade DESC, starttime ASC',
                (int) $GLOBALS['USER']->id
            );
            return array_values(array_map(fn($row) => $row->studentfirstname, $rows));
        };

        $this->assertSame(['Bia', 'Caio', 'Ana'], $order());
        $this->hide_grades(true);
        $this->assertSame(['Ana', 'Bia', 'Caio'], $order());
    }

    /**
     * Every checkbox of the slot list has a name that says what it does and to whom, and the read-only attendance icon
     * has a text.
     */
    #[RunInSeparateProcess]
    public function test_slot_list_checkboxes_are_named(): void {
        $slot = $this->make_slot([$this->students[0]]);
        $app = $slot->get_appointments()[0];
        $names = function (string $html): array {
            $dom = new \DOMDocument();
            @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
            $names = [];
            foreach ((new \DOMXPath($dom))->query('//table[@id="slotmanager"]//input[@type="checkbox"]') as $box) {
                $names[$box->getAttribute('name')] = $box->getAttribute('aria-label');
            }
            return $names;
        };

        $boxes = $names($this->render_page($this->teacher, 'teacherview.php', ['subpage' => 'myappointments']));
        $this->assertSame(['selectedslot[]', 'seen[]'], array_keys($boxes));
        $this->assertSame(get_string('seenstudent', 'scheduler', 'Ana Silva'), $boxes['seen[]']);
        $this->assertStringContainsString(\mod_scheduler_renderer::usertime($slot->starttime), $boxes['selectedslot[]']);
        $this->assertStringContainsString(fullname($this->teacher), $boxes['selectedslot[]']);

        $observer = $this->make_observer();
        $html = $this->render_page($observer, 'teacherview.php');
        $this->assertSame([], $names($html));
        $icon = fn(string $html): string => preg_match('~<[^>]*statictickbox[^>]*>~', $html, $m) ? $m[0] : '';
        $this->assertStringContainsString('"' . get_string('notseen', 'scheduler') . '"', $icon($html));
        $app->attended = 1;
        $app->save();
        $html = $this->render_page($observer, 'teacherview.php');
        $this->assertStringContainsString('"' . get_string('seen', 'scheduler') . '"', $icon($html));
    }

    /**
     * An Excel export grouped by slot with only slot fields, or with one other column, is built.
     *
     * @param string[] $fieldids
     * @param int $merges the merged ranges expected on the page
     */
    #[DataProvider('summary_fields')]
    public function test_grouped_excel_export(array $fieldids, int $merges): void {
        global $PAGE;
        $this->make_slot([$this->students[0]]);
        $fields = array_values(array_filter(
            scheduler_get_export_fields($this->scheduler),
            fn($field) => in_array($field->get_id(), $fieldids, true)
        ));
        $this->assertCount(count($fieldids), $fields);
        foreach ($fields as $field) {
            $field->set_renderer($PAGE->get_renderer('mod_scheduler'));
        }
        $canvas = new class extends \scheduler_excel_canvas {
            /** @var array the ranges merged */
            public $merged = [];

            #[\Override]
            public function merge_cells($row, $fromcol, $tocol) {
                $this->merged[] = [$fromcol, $tocol];
                parent::merge_cells($row, $fromcol, $tocol);
            }
        };
        (new \scheduler_export($canvas))->build($this->scheduler, $fields, 'appointmentsgrouped', 0, null, 0, false, false);
        $this->assertCount($merges, $canvas->merged);
    }

    /**
     * Fields of a grouped export and the merges they need.
     *
     * @return array
     */
    public static function summary_fields(): array {
        return [
            'slot fields only' => [['date', 'location'], 0],
            'one other column' => [['date', 'studentfullname'], 0],
            'two other columns' => [['date', 'studentfullname', 'grade'], 1],
        ];
    }
}
