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
 * Tests of the student page and of the student-side writes.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use mod_scheduler\local\booking;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\scheduler_permissions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * What a student sees outside the booking period and for a group's booking, how a booking is counted and written, and
 * who sees the course group generated for a slot.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(booking::class)]
#[CoversClass(slot::class)]
#[CoversClass(model\appointment::class)]
#[CoversClass(model\mvc_child_list::class)]
#[CoversClass(course_group_helper::class)]
#[CoversClass(\mod_scheduler_renderer::class)]
#[CoversFunction('scheduler_create_coursegroup')]
#[CoversFunction('scheduler_cancel_booking')]
final class student_booking_page_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var \stdClass editing teacher */
    private $teacher;
    /** @var \stdClass[] students, the first two in the group */
    private $students = [];
    /** @var \stdClass group of the first two students */
    private $group;

    /**
     * Create the course, its users and the group.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/renderable.php');
        require_once($CFG->dirroot . '/mod/scheduler/slotforms.php');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        for ($i = 0; $i < 4; $i++) {
            $this->students[] = $gen->create_and_enrol($this->course, 'student');
        }
        $this->group = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Team Blue']);
        foreach ([0, 1] as $i) {
            $gen->create_group_member(['groupid' => $this->group->id, 'userid' => $this->students[$i]->id]);
        }
    }

    /**
     * Create an activity with one slot tomorrow.
     *
     * @param array $record activity fields
     * @param int $exclusivity places of the slot
     * @param int[] $studentids students booked into it
     * @return scheduler
     */
    private function make_scheduler(array $record = [], int $exclusivity = 0, array $studentids = []): scheduler {
        $instance = $this->getDataGenerator()->create_module('scheduler', $record + ['course' => $this->course->id], [
            'slottimes' => [time() + DAYSECS],
            'slotteachers' => [$this->teacher->id],
            'slotexclusivity' => [$exclusivity],
            'slotstudents' => [$studentids],
        ]);
        return scheduler::load_by_id($instance->id);
    }

    /**
     * The only slot of an activity.
     *
     * @param scheduler $scheduler
     * @return slot
     */
    private static function slot(scheduler $scheduler): slot {
        return $scheduler->get_all_slots()[0];
    }

    /**
     * Book the only slot of an activity as a student.
     *
     * @param scheduler $scheduler
     * @param \stdClass $student
     * @param int $groupid
     * @return string the message shown, '' when booked
     */
    private function book(scheduler $scheduler, \stdClass $student, int $groupid = 0): string {
        $this->setUser($student);
        return booking::book($scheduler, (int) self::slot($scheduler)->id, (int) $student->id, $groupid);
    }

    /**
     * The student page as a student sees it, included the way view.php does.
     *
     * @param scheduler $scheduler
     * @param \stdClass $student
     * @param array $get request parameters
     * @return string
     */
    private function page(scheduler $scheduler, \stdClass $student, array $get = []): string {
        global $CFG, $DB, $PAGE, $OUTPUT, $USER;
        $this->setUser($student);
        $_GET = $get;
        $_POST = ['sesskey' => sesskey()];
        $scheduler = scheduler::load_by_id($scheduler->id);
        $cm = $scheduler->get_cm();
        $course = $DB->get_record('course', ['id' => $cm->course]);
        $context = $scheduler->get_context();
        $permissions = new scheduler_permissions($context, $USER->id);
        $PAGE = new \moodle_page();
        $GLOBALS['PAGE'] = $PAGE;
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $cm->id]);
        $PAGE->set_context($context);
        $output = $PAGE->get_renderer('mod_scheduler');
        $action = 'view';
        $subaction = '';
        $offset = -1;
        ob_start();
        include($CFG->dirroot . '/mod/scheduler/studentview.php');
        return ob_get_clean();
    }

    /**
     * Outside the booking period the student still reads their own appointments; nothing can be booked or cancelled.
     */
    public function test_own_appointments_outside_the_booking_period(): void {
        global $DB;
        set_config('groupscheduling', 1, 'mod_scheduler');
        $student = $this->students[0];
        // The student may book again, so only the period keeps the free slot from them.
        $scheduler = $this->make_scheduler(['bookingrouping' => 0, 'maxbookings' => 0], 0, [$student->id]);
        $DB->set_field('scheduler_slots', 'appointmentlocation', 'Room 42', ['schedulerid' => $scheduler->id]);
        $this->getDataGenerator()->get_plugin_generator('mod_scheduler')->create_slot([
            'schedulerid' => $scheduler->cmid,
            'teacherid' => $this->teacher->id,
            'starttime' => time() + 2 * DAYSECS,
            'duration' => 10,
            'location' => 'Free room',
        ]);

        $periods = [
            'bookingended' => ['bookingend' => time() - HOURSECS],
            'bookingnotstarted' => ['bookingstart' => time() + HOURSECS],
        ];
        foreach ($periods as $message => $dates) {
            $DB->update_record('scheduler', ['id' => $scheduler->id, 'bookingstart' => 0, 'bookingend' => 0]);
            $DB->update_record('scheduler', ['id' => $scheduler->id] + $dates);
            $html = $this->page($scheduler, $student, ['appointgroup' => 0]);
            $this->assertStringContainsString(get_string($message, 'scheduler', userdate(reset($dates))), $html);
            $this->assertStringContainsString(get_string('upcomingslots', 'scheduler'), $html, $message);
            $this->assertStringContainsString('Room 42', $html, $message);
            $this->assertStringNotContainsString('Free room', $html, $message);
            $this->assertStringNotContainsString('slotbookertable', $html, $message);
            $this->assertStringNotContainsString('cancelbooking', $html, $message);
            $this->assertStringNotContainsString('appointgroupform', $html, $message);
        }

        // Control: while booking is open, the free slot, the group menu and the cancel button are there.
        $DB->update_record('scheduler', ['id' => $scheduler->id, 'bookingstart' => 0, 'bookingend' => 0]);
        $html = $this->page($scheduler, $student, ['appointgroup' => 0]);
        foreach (['Room 42', 'Free room', 'slotbookertable', 'cancelbooking', 'appointgroupform'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    /**
     * "Cancel booking" is offered for the person or group the booking was made for, and names the group otherwise.
     */
    public function test_cancel_is_offered_for_whom_the_booking_was_made(): void {
        global $DB;
        set_config('groupscheduling', 1, 'mod_scheduler');
        $student = $this->students[0];
        $groupid = (int) $this->group->id;
        $scheduler = $this->make_scheduler(['bookingrouping' => 0]);
        $this->assertSame('', $this->book($scheduler, $this->students[1], $groupid));
        $forgroup = get_string('bookedforgroup', 'scheduler', 'Team Blue');

        $html = $this->page($scheduler, $student, ['appointgroup' => 0]);
        $this->assertStringNotContainsString('cancelbooking', $html);
        $this->assertStringContainsString($forgroup, $html);
        $html = $this->page($scheduler, $student, ['appointgroup' => $groupid]);
        $this->assertStringContainsString('cancelbooking', $html);
        $this->assertStringNotContainsString($forgroup, $html);

        // A booking of their own: the other way round.
        $DB->set_field('scheduler_appointment', 'bookinggroupid', 0, []);
        $html = $this->page($scheduler, $student, ['appointgroup' => $groupid]);
        $this->assertStringNotContainsString('cancelbooking', $html);
        $this->assertStringContainsString(get_string('bookedformyself', 'scheduler'), $html);
        $this->assertStringContainsString('cancelbooking', $this->page($scheduler, $student, ['appointgroup' => 0]));

        // A booking from before groups were recorded is cancelled either way.
        $DB->set_field('scheduler_appointment', 'bookinggroupid', -1, []);
        $this->assertStringContainsString('cancelbooking', $this->page($scheduler, $student, ['appointgroup' => 0]));
        $this->assertStringContainsString('cancelbooking', $this->page($scheduler, $student, ['appointgroup' => $groupid]));
    }

    /**
     * With group booking turned off, a member cancels their own appointment of the group's booking, and only that one.
     */
    public function test_group_booking_is_cancellable_once_groups_are_off(): void {
        global $DB;
        set_config('groupscheduling', 1, 'mod_scheduler');
        $student = $this->students[0];
        $scheduler = $this->make_scheduler(['bookingrouping' => 0]);
        $this->assertSame('', $this->book($scheduler, $student, (int) $this->group->id));
        $slotid = (int) self::slot($scheduler)->id;

        // Control: with group booking on, "Myself" cancels nothing of the group's.
        $this->assertSame([], booking::cancel($scheduler, $slotid, (int) $student->id, 0));
        $this->assertSame(2, $DB->count_records('scheduler_appointment', ['slotid' => $slotid]));

        $DB->set_field('scheduler', 'bookingrouping', -1, ['id' => $scheduler->id]);
        $scheduler = scheduler::load_by_id($scheduler->id);
        $this->assertStringContainsString('cancelbooking', $this->page($scheduler, $student));
        $this->assertCount(1, booking::cancel($scheduler, $slotid, (int) $student->id, 0));
        $this->assertEquals(
            [$this->students[1]->id],
            $DB->get_fieldset_select('scheduler_appointment', 'studentid', 'slotid = ?', [$slotid])
        );
    }

    /**
     * A cancellation that finds nothing to cancel says so; one that cancels says nothing.
     */
    public function test_cancelling_nothing_is_reported(): void {
        set_config('groupscheduling', 1, 'mod_scheduler');
        $student = $this->students[0];
        $scheduler = $this->make_scheduler(['bookingrouping' => 0]);
        $this->assertSame('', $this->book($scheduler, $student, (int) $this->group->id));
        $slotid = (int) self::slot($scheduler)->id;
        // The page loads the controller, whose function the action calls.
        $this->page($scheduler, $student, ['appointgroup' => 0]);
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]);
        $cancel = function (int $groupid) use ($scheduler, $student, $slotid, $url): array {
            \core\notification::fetch();
            try {
                scheduler_cancel_booking($scheduler, $slotid, (int) $student->id, $groupid, $url);
                $this->fail('Expected the redirect of the action');
            } catch (\moodle_exception $e) {
                $this->assertSame('redirecterrordetected', $e->errorcode, $e->getMessage());
            }
            return array_map(fn($notification) => $notification->get_message(), \core\notification::fetch());
        };

        $this->assertSame([get_string('nothingcancelled', 'scheduler')], $cancel(0));
        $this->assertSame([], $cancel((int) $this->group->id));

        // The action of the page is this function.
        global $CFG;
        $source = file_get_contents($CFG->dirroot . '/mod/scheduler/studentview.controller.php');
        $this->assertSame(1, preg_match('~if \(\$action == \'cancelbooking\'\) \{(.*?)\n\}~s', $source, $m));
        $this->assertStringContainsString('scheduler_cancel_booking($scheduler, $slotid', $m[1]);
    }

    /**
     * A group needs as many places as it has members still to book; one place too few is refused with the group's message.
     */
    public function test_group_booking_counts_only_the_members_to_book(): void {
        global $DB;
        set_config('groupscheduling', 1, 'mod_scheduler');
        $student = $this->students[0];
        $groupid = (int) $this->group->id;

        // Two members, one of them booked already, and two places: the place left is enough.
        $scheduler = $this->make_scheduler(['bookingrouping' => 0], 2, [$this->students[1]->id]);
        $this->assertSame('', $this->book($scheduler, $student, $groupid));
        $this->assertSame(2, $DB->count_records('scheduler_appointment', ['slotid' => self::slot($scheduler)->id]));

        // The one place taken by somebody else: one member short, answered as a group.
        $scheduler = $this->make_scheduler(['bookingrouping' => 0], 2, [$this->students[1]->id, $this->students[2]->id]);
        $this->assertSame(get_string('notenoughplaces', 'scheduler'), $this->book($scheduler, $student, $groupid));
        $this->assertSame(2, $DB->count_records('scheduler_appointment', ['slotid' => self::slot($scheduler)->id]));

        // Control: the same slot answers a single student as before.
        $this->assertSame(get_string('slot_is_just_in_use', 'scheduler'), $this->book($scheduler, $student));
    }

    /**
     * A group with nobody left to book is told so instead of being answered as booked: here the restriction of the
     * activity keeps out the member who books, and the other one has an appointment.
     */
    public function test_group_with_nobody_left_to_book(): void {
        global $CFG, $DB;
        $CFG->enableavailability = 1;
        set_config('groupscheduling', 1, 'mod_scheduler');
        $gen = $this->getDataGenerator();
        $admitted = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $admitted->id, 'userid' => $this->students[1]->id]);
        $scheduler = $this->make_scheduler(['bookingrouping' => 0], 5, [$this->students[1]->id]);
        $restriction = \core_availability\tree::get_root_json([\availability_group\condition::get_json($admitted->id)]);
        $DB->set_field('course_modules', 'availability', json_encode($restriction), ['id' => $scheduler->cmid]);
        rebuild_course_cache($this->course->id, true);

        $message = $this->book($scheduler, $this->students[0], (int) $this->group->id);

        $this->assertSame(get_string('groupalreadyinslot', 'scheduler'), $message);
        $this->assertSame(1, $DB->count_records('scheduler_appointment', ['slotid' => self::slot($scheduler)->id]));
    }

    /**
     * The database writes of booking, of cancelling and of marking one student as seen do not grow with the bookings the
     * slot already has.
     */
    public function test_booking_writes_do_not_grow_with_the_slot(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $students = [];
        for ($i = 0; $i < 12; $i++) {
            $students[] = (int) $gen->create_and_enrol($this->course, 'student')->id;
        }
        $measure = function (int $booked) use ($students, $DB): array {
            $scheduler = $this->make_scheduler(['grade' => 100], 0, array_slice($students, 0, $booked));
            // The calendar as the bookings left it.
            self::slot($scheduler)->save();
            $this->assertSame($booked + 1, $DB->count_records('event', ['instance' => $scheduler->id]));
            $student = $this->students[0];
            $before = $DB->perf_get_writes();
            $this->assertSame('', $this->book($scheduler, $student));
            $writes = [$DB->perf_get_writes() - $before];
            $this->assertSame($booked + 2, $DB->count_records('event', ['instance' => $scheduler->id]));
            $before = $DB->perf_get_writes();
            $this->assertCount(1, booking::cancel($scheduler, (int) self::slot($scheduler)->id, (int) $student->id, 0));
            $writes[] = $DB->perf_get_writes() - $before;
            $this->assertSame($booked + 1, $DB->count_records('event', ['instance' => $scheduler->id]));
            $slot = self::slot($scheduler);
            $slot->get_appointments()[0]->attended = 1;
            $before = $DB->perf_get_writes();
            $slot->save();
            $writes[] = $DB->perf_get_writes() - $before;
            $this->assertSame($booked, $DB->count_records('event', ['instance' => $scheduler->id]));
            return $writes;
        };

        // The first bookings warm the caches and create the grade item's rows.
        $measure(2);
        $this->assertSame($measure(3), $measure(12));
    }

    /**
     * Booking and cancelling write the events of the student concerned and of the teacher, and no other student's: events
     * are named in the language of whoever saves them, so another student's may read differently without being wrong.
     */
    public function test_booking_leaves_the_events_of_the_others(): void {
        global $DB;
        $scheduler = $this->make_scheduler([], 0, [$this->students[1]->id]);
        self::slot($scheduler)->save();
        $name = fn(\stdClass $user) => $DB->get_field('event', 'name', ['instance' => $scheduler->id, 'userid' => $user->id]);
        $DB->set_field('event', 'name', 'Encontro', ['instance' => $scheduler->id]);

        $this->assertSame('', $this->book($scheduler, $this->students[0]));
        $this->assertSame('Encontro', $name($this->students[1]));
        $this->assertStringContainsString(fullname($this->teacher), $name($this->students[0]));
        $this->assertStringContainsString(fullname($this->students[0]), $name($this->teacher));
        $this->assertStringContainsString(fullname($this->students[1]), $name($this->teacher));

        $this->assertCount(
            1,
            booking::cancel($scheduler, (int) self::slot($scheduler)->id, (int) $this->students[0]->id, 0)
        );
        $this->assertSame('Encontro', $name($this->students[1]));
        $this->assertFalse($name($this->students[0]));
        $this->assertStringNotContainsString(fullname($this->students[0]), $name($this->teacher));
    }

    /**
     * A change of the slot still reaches every booked student's event, and a change of one appointment its row.
     */
    public function test_slot_changes_still_reach_every_event(): void {
        global $DB;
        $scheduler = $this->make_scheduler(['grade' => 100], 0, [$this->students[0]->id, $this->students[1]->id]);
        $slot = self::slot($scheduler);
        $slot->save();
        $events = $DB->get_records('event', ['instance' => $scheduler->id], 'id');
        $this->assertCount(3, $events);

        // Saved again with nothing changed, no event is written.
        $DB->set_field('event', 'timemodified', 1, []);
        self::slot($scheduler)->save();
        $this->assertSame(3, $DB->count_records('event', ['timemodified' => 1]));

        $slot = self::slot($scheduler);
        $slot->starttime += HOURSECS;
        $slot->get_appointments()[1]->grade = 0;
        $slot->save();
        $this->assertSame(3, $DB->count_records('event', ['timestart' => $slot->starttime, 'instance' => $scheduler->id]));
        $this->assertSame('0', (string) $DB->get_field(
            'scheduler_appointment',
            'grade',
            ['studentid' => $this->students[1]->id, 'slotid' => $slot->id]
        ));

        // From 0 back to no grade is a change too.
        $slot = self::slot($scheduler);
        $slot->get_appointments()[1]->grade = null;
        $slot->save();
        $this->assertNull($DB->get_field(
            'scheduler_appointment',
            'grade',
            ['studentid' => $this->students[1]->id, 'slotid' => $slot->id],
            MUST_EXIST
        ));
    }

    /**
     * The course group of a slot is seen by the course only when the slot shows its members to everybody.
     */
    public function test_generated_group_follows_the_visibility_of_the_slot(): void {
        global $DB;
        [$first, $second, $outsider] = $this->students;
        // What the participants page reads for its groups column.
        $seen = function (\stdClass $viewer, \stdClass $student, int $groupid): bool {
            $this->setUser($viewer);
            return in_array($groupid, array_map('intval', groups_get_user_groups($this->course->id, $student->id)[0]), true);
        };
        // Per visibility: whether a member and an outsider see a member's group.
        $expected = [
            SCHEDULER_VISIBILITY_ALL => [true, true],
            SCHEDULER_VISIBILITY_SLOT => [true, false],
            SCHEDULER_VISIBILITY_ANONYMOUS => [false, false],
        ];
        foreach ($expected as $visibility => [$member, $other]) {
            $scheduler = $this->make_scheduler(['groupcreation' => 2, 'visibility' => $visibility]);
            $this->assertSame('', $this->book($scheduler, $first));
            $this->assertSame('', $this->book($scheduler, $second));
            $groupid = (int) $DB->get_field('scheduler_slots', 'coursegroupid', ['schedulerid' => $scheduler->id]);
            $this->assertEqualsCanonicalizing(
                [$first->id, $second->id],
                $DB->get_fieldset_select('groups_members', 'userid', 'groupid = ?', [$groupid]),
                "visibility $visibility"
            );
            $this->assertTrue($seen($first, $first, $groupid), "own group, visibility $visibility");
            $this->assertSame($member, $seen($second, $first, $groupid), "co-booked student, visibility $visibility");
            $this->assertSame($other, $seen($outsider, $first, $groupid), "other student, visibility $visibility");
            $this->assertTrue($seen($this->teacher, $first, $groupid), "teacher, visibility $visibility");
            $this->setAdminUser();
            self::slot($scheduler)->delete();
        }
    }

    /**
     * Whoever removes the booking, the student leaves the generated group: a teacher-side role without
     * moodle/course:viewhiddengroups does not see the group, and the membership still goes.
     */
    public function test_group_membership_goes_when_the_remover_cannot_see_the_group(): void {
        global $DB;
        $scheduler = $this->make_scheduler(['groupcreation' => 2, 'visibility' => SCHEDULER_VISIBILITY_ANONYMOUS]);
        $this->assertSame('', $this->book($scheduler, $this->students[0]));
        $this->assertSame('', $this->book($scheduler, $this->students[1]));
        $groupid = (int) $DB->get_field('scheduler_slots', 'coursegroupid', ['schedulerid' => $scheduler->id]);

        $this->setUser($this->students[2]);
        $this->assertFalse(groups_is_member($groupid, $this->students[0]->id));
        $scheduler->delete_appointment(self::slot($scheduler)->get_student_appointment($this->students[0]->id)->id);
        $this->assertEquals(
            [$this->students[1]->id],
            $DB->get_fieldset_select('groups_members', 'userid', 'groupid = ?', [$groupid])
        );
    }

    /**
     * Changing the visibility of a slot in its form changes that of its generated group; a save that leaves the slot's
     * visibility alone leaves a visibility the teacher gave the group.
     */
    public function test_group_visibility_follows_the_slot_form(): void {
        global $DB, $PAGE, $output;
        $this->setUser($this->teacher);
        $PAGE->set_url('/mod/scheduler/view.php');
        $scheduler = $this->make_scheduler(['groupcreation' => 2, 'visibility' => SCHEDULER_VISIBILITY_ALL]);
        $this->assertSame('', $this->book($scheduler, $this->students[0]));
        $this->setUser($this->teacher);
        $output = $PAGE->get_renderer('mod_scheduler');
        $slot = self::slot($scheduler);
        $save = function (int $visibility, string $location) use ($scheduler, $slot): int {
            global $DB;
            $app = $scheduler->get_slot($slot->id)->get_appointments()[0];
            $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]);
            $form = new \scheduler_editslot_form($url, $scheduler, $scheduler->get_cm(), '', ['slotid' => (int) $slot->id]);
            $editor = fn() => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()];
            $form->save_slot((int) $slot->id, (object) [
                'starttime' => $slot->starttime, 'duration' => 10, 'exclusivityenable' => 0, 'exclusivity' => 0,
                'teacherid' => $slot->teacherid, 'appointmentlocation' => $location, 'visibility' => $visibility,
                'meetingurl' => '', 'hideuntil' => 0, 'emaildate' => 0, 'notes_editor' => $editor(),
                'bookinggroupid' => 0, 'appointment_repeats' => 1, 'deletestudent' => [0], 'appointid' => [$app->id],
                'studentid' => [$app->studentid], 'grade' => [-1], 'appointmentnote_editor' => [$editor()],
            ]);
            $groupid = $DB->get_field('scheduler_slots', 'coursegroupid', ['id' => $slot->id]);
            return (int) $DB->get_field('groups', 'visibility', ['id' => $groupid], MUST_EXIST);
        };

        $this->assertSame((int) GROUPS_VISIBILITY_ALL, $save(SCHEDULER_VISIBILITY_ALL, 'A'));
        $this->assertSame((int) GROUPS_VISIBILITY_OWN, $save(SCHEDULER_VISIBILITY_ANONYMOUS, 'A'));
        $this->assertSame((int) GROUPS_VISIBILITY_MEMBERS, $save(SCHEDULER_VISIBILITY_SLOT, 'A'));
        $DB->set_field('groups', 'visibility', GROUPS_VISIBILITY_NONE, ['courseid' => $this->course->id]);
        $this->assertSame((int) GROUPS_VISIBILITY_NONE, $save(SCHEDULER_VISIBILITY_SLOT, 'B'));
    }

    /**
     * The toggle of a slot's student list holds both arrows, named once by the button; the state picks the one shown.
     */
    public function test_participants_toggle_holds_both_icons(): void {
        global $CFG, $PAGE;
        $scheduler = $this->make_scheduler([], 0, [$this->students[0]->id]);
        $PAGE->set_url('/mod/scheduler/view.php');
        $list = new \scheduler_student_list($scheduler);
        $list->add_student(self::slot($scheduler)->get_appointments()[0], false);
        $list->expanded = false;
        $html = $PAGE->get_renderer('mod_scheduler')->render($list);

        $this->assertSame(1, preg_match('~<button[^>]*studentlist-togglebutton.*?</button>~s', $html, $m));
        $label = get_string('showparticipants', 'scheduler');
        $this->assertStringContainsString('aria-label="' . $label . '"', $m[0]);
        foreach (['collapsed', 'expanded'] as $state) {
            $this->assertSame(1, preg_match('~<span class="studentlist-' . $state . 'icon">(.*?)</span>~s', $m[0], $icon), $state);
            $this->assertStringNotContainsString($label, $icon[1], $state);
        }

        $css = preg_replace('~\s+~', ' ', file_get_contents($CFG->dirroot . '/mod/scheduler/styles.css'));
        $this->assertStringContainsString(
            '.studentlist-togglebutton[aria-expanded="true"] .studentlist-collapsedicon, '
                . '.path-mod-scheduler .studentlist-togglebutton[aria-expanded="false"] .studentlist-expandedicon '
                . '{ display: none; }',
            $css
        );
    }
}
