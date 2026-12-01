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
 * Tests of the teacher-side write doors: send message, add session, save slot and save appointment.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\scheduler_permissions;

/**
 * Each refusal is entered through the function the page calls, asserts the error and that nothing was written,
 * beside a control that is accepted and writes.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('scheduler_action_dosendmessage')]
#[CoversFunction('scheduler_action_doaddsession')]
#[CoversClass(\scheduler_editslot_form::class)]
#[CoversClass(\scheduler_editappointment_form::class)]
#[CoversClass(local\teacher\rules::class)]
final class teacher_doors_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler under test */
    private $scheduler;
    /** @var \stdClass non-editing teacher */
    private $teacher;
    /** @var \stdClass second non-editing teacher */
    private $teacher2;
    /** @var \stdClass editing teacher */
    private $editor;
    /** @var \stdClass student */
    private $student;
    /** @var \stdClass second student */
    private $student2;
    /** @var \stdClass user of another course */
    private $outsider;

    /**
     * Load the teacher-side scripts and create the course, users and scheduler.
     */
    protected function setUp(): void {
        global $CFG, $PAGE, $output;
        parent::setUp();
        $this->resetAfterTest();

        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/renderable.php');
        require_once($CFG->dirroot . '/mod/scheduler/slotforms.php');
        require_once($CFG->dirroot . '/mod/scheduler/appointmentforms.php');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'teacher');
        $this->teacher2 = $gen->create_and_enrol($this->course, 'teacher');
        $this->editor = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $this->student2 = $gen->create_and_enrol($this->course, 'student');
        $this->outsider = $gen->create_and_enrol($gen->create_course(), 'student');
        $instance = $gen->create_module('scheduler', ['course' => $this->course->id, 'grade' => 10, 'usenotes' => 3]);
        $this->scheduler = scheduler::load_by_id($instance->id);
        self::load_controller($this->scheduler);

        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $PAGE->set_context($this->scheduler->get_context());
        $output = $PAGE->get_renderer('mod_scheduler');
    }

    /**
     * Load teacherview.controller.php for its functions, with the variables of the page that includes it; the
     * empty action performs nothing.
     *
     * @param scheduler $scheduler
     */
    private static function load_controller(scheduler $scheduler): void {
        global $CFG, $USER;
        $_POST['sesskey'] = sesskey();
        $action = '';
        $permissions = new scheduler_permissions($scheduler->get_context(), $USER->id);
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]);
        require_once($CFG->dirroot . '/mod/scheduler/teacherview.controller.php');
    }

    /**
     * Give a capability to an archetype role in the scheduler's context.
     *
     * @param string $capability
     * @param string $archetype role short name
     */
    private function allow(string $capability, string $archetype): void {
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => $archetype]);
        assign_capability($capability, CAP_ALLOW, $roleid, $this->scheduler->get_context()->id, true);
        accesslib_clear_all_caches_for_unit_testing();
    }

    /**
     * Create a slot of a teacher with bookings.
     *
     * @param int $teacherid
     * @param int $starttime
     * @param int[] $studentids
     * @return slot
     */
    private function make_slot(int $teacherid, int $starttime, array $studentids = []): slot {
        $slot = new slot($this->scheduler);
        $slot->teacherid = $teacherid;
        $slot->starttime = $starttime;
        $slot->duration = 30;
        $slot->exclusivity = 0;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $this->scheduler->visibility;
        foreach ($studentids as $studentid) {
            $app = $slot->create_appointment();
            $app->studentid = $studentid;
            $app->attended = 0;
            $app->appointmentnote = 'note of ' . $studentid;
            $app->appointmentnoteformat = FORMAT_HTML;
            $app->teachernote = 'confidential of ' . $studentid;
            $app->teachernoteformat = FORMAT_HTML;
        }
        $slot->save();
        return $this->scheduler->get_slot($slot->id);
    }

    /**
     * An empty editor value with a fresh draft area.
     *
     * @param string $text
     * @return array
     */
    private static function editor(string $text = ''): array {
        return ['text' => $text, 'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()];
    }

    /**
     * Call a door that ends in a redirect, which PHPUnit turns into an exception.
     *
     * @param callable $call
     */
    private function call_redirecting(callable $call): void {
        try {
            $call();
            $this->fail('Expected a redirect');
        } catch (\moodle_exception $e) {
            $this->assertSame('redirecterrordetected', $e->errorcode);
        }
    }

    /**
     * Assert that a callable throws a moodle_exception with the given error code.
     *
     * @param string $errorcode
     * @param callable $call
     */
    private function assert_refused(string $errorcode, callable $call): void {
        try {
            $call();
            $this->fail("Expected the '{$errorcode}' refusal");
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
    }

    /**
     * M2: a message goes only to students of this activity; any other recipient refuses the whole send.
     */
    public function test_sendmessage_recipients(): void {
        $this->setUser($this->teacher);
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $data = [
            'recipient' => [$this->student->id => 1, $this->outsider->id => 1],
            'copytomyself' => 0,
            'subject' => 'Hello',
            'body' => ['text' => '<p>Hi</p>', 'format' => FORMAT_HTML],
        ];

        $sink = $this->redirectMessages();
        $this->assert_refused('invaliduser', fn() => scheduler_action_dosendmessage($this->scheduler, $data, $url));
        $this->assertSame(0, $sink->count());

        $data['recipient'] = [$this->student->id => 1, $this->student2->id => 0];
        $this->call_redirecting(fn() => scheduler_action_dosendmessage($this->scheduler, $data, $url));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame((int) $this->student->id, (int) $messages[0]->useridto);
        $sink->close();
    }

    /**
     * H1: the HTML body of a message is cleaned for every format and the message names the course.
     */
    public function test_sendmessage_body_is_cleaned(): void {
        $this->setUser($this->teacher);
        $body = '<strong>ok</strong><script>alert(1)</script><img src=x onerror=alert(1)>';
        foreach ([FORMAT_HTML, FORMAT_MARKDOWN, FORMAT_MOODLE] as $format) {
            $message = scheduler_build_invitation($this->scheduler, $this->teacher, $this->student->id, 'Hi', $body, $format);
            $this->assertStringNotContainsString('<script', $message->fullmessagehtml, "format {$format}");
            $this->assertStringNotContainsString('onerror', $message->fullmessagehtml, "format {$format}");
            $this->assertSame((int) $this->course->id, (int) $message->courseid);
        }
        // Control: markup the cleaner allows survives.
        $message = scheduler_build_invitation($this->scheduler, $this->teacher, $this->student->id, 'Hi', $body, FORMAT_HTML);
        $this->assertStringContainsString('<strong>ok</strong>', $message->fullmessagehtml);
    }

    /**
     * H1, through the door: the sent notification's stored HTML carries no script.
     */
    public function test_sendmessage_door_sends_cleaned_html(): void {
        global $DB;
        $this->setUser($this->teacher);
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $data = [
            'recipient' => [$this->student->id => 1],
            'copytomyself' => 0,
            'subject' => 'Hello',
            'body' => ['text' => '<strong>ok</strong><script>alert(1)</script>', 'format' => FORMAT_HTML],
        ];
        $sink = $this->redirectMessages();
        $this->call_redirecting(fn() => scheduler_action_dosendmessage($this->scheduler, $data, $url));
        $html = $sink->get_messages()[0]->fullmessagehtml;
        $sink->close();
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('<strong>ok</strong>', $html);
    }

    /**
     * Form data of "add session" for tomorrow 10:00-11:00 in two 30-minute slots.
     *
     * @param int $teacherid posted teacher
     * @param bool $force forcewhenoverlap
     * @return \stdClass
     */
    private function session_data(int $teacherid, bool $force): \stdClass {
        $data = (object) [
            'rangestart' => usergetmidnight(time() + DAYSECS),
            'rangeend' => 0,
            'starthour' => 10,
            'startminute' => 0,
            'endhour' => 11,
            'endminute' => 0,
            'divide' => 1,
            'duration' => 30,
            'break' => 0,
            'forcewhenoverlap' => (int) $force,
            'teacherid' => $teacherid,
            'appointmentlocation' => '',
            'visibility' => $this->scheduler->visibility,
            'meetingurl' => '',
            'exclusivityenable' => 1,
            'exclusivity' => 1,
            'hideuntilrel' => 0,
            'emaildaterel' => -1,
            'notes_editor' => self::editor(),
        ];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $data->$day = 1;
        }
        return $data;
    }

    /**
     * Count the slots of a teacher in the test scheduler.
     *
     * @param \stdClass $teacher
     * @return int
     */
    private function count_slots(\stdClass $teacher): int {
        global $DB;
        return $DB->count_records('scheduler_slots', ['schedulerid' => $this->scheduler->id, 'teacherid' => $teacher->id]);
    }

    /**
     * An "add session" form bound to the test scheduler.
     *
     * @return \scheduler_addsession_form
     */
    private function session_form(): \scheduler_addsession_form {
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        return new \scheduler_addsession_form($url, $this->scheduler, $this->scheduler->get_cm(), '');
    }

    /**
     * Session data that spans a month in five-minute slots: far over the limit of one request.
     *
     * @return \stdClass
     */
    private function huge_session(): \stdClass {
        $data = $this->session_data((int) $this->teacher->id, false);
        $data->rangeend = $data->rangestart + 30 * DAYSECS;
        $data->starthour = 0;
        $data->endhour = 23;
        $data->endminute = 55;
        $data->duration = 5;
        return $data;
    }

    /**
     * M5a: a session that would add more slots than the limit is refused by the form and by the action, which
     * inserts nothing; a small session is accepted by both.
     */
    public function test_addsession_slot_count_is_limited(): void {
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $this->setUser($this->teacher);

        $errors = $this->session_form()->validation((array) $this->huge_session(), []);
        $this->assertArrayHasKey('rangeend', $errors);
        $this->assertStringContainsString('at most 1000', $errors['rangeend']);
        $this->assertSame([], $this->session_form()->validation((array) $this->session_data((int) $this->teacher->id, false), []));

        $this->assert_refused(
            'toomanyslots',
            fn() => scheduler_action_doaddsession($this->scheduler, $this->huge_session(), $url)
        );
        $this->assertSame(0, $this->count_slots($this->teacher));

        // Control: the small session of the other tests is created.
        $this->call_redirecting(
            fn() => scheduler_action_doaddsession($this->scheduler, $this->session_data((int) $this->teacher->id, false), $url)
        );
        $this->assertSame(2, $this->count_slots($this->teacher));
    }

    /**
     * The add-session action stores a meeting link only when it is an http(s) address, as the form requires.
     */
    public function test_addsession_stores_only_a_clean_meeting_link(): void {
        global $DB;
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $this->setUser($this->teacher);
        $data = $this->session_data((int) $this->teacher->id, false);
        $data->meetingurl = 'javascript:alert(1)';
        $this->call_redirecting(fn() => scheduler_action_doaddsession($this->scheduler, $data, $url));
        $links = $DB->get_fieldset('scheduler_slots', 'meetingurl', ['schedulerid' => $this->scheduler->id]);
        $this->assertNotEmpty($links);
        $this->assertSame([''], array_values(array_unique($links)));

        // Control: an http(s) link is stored as posted.
        $DB->delete_records('scheduler_slots', ['schedulerid' => $this->scheduler->id]);
        $data->meetingurl = 'https://meet.example.com/room';
        $this->call_redirecting(fn() => scheduler_action_doaddsession($this->scheduler, $data, $url));
        $links = $DB->get_fieldset('scheduler_slots', 'meetingurl', ['schedulerid' => $this->scheduler->id]);
        $this->assertSame(['https://meet.example.com/room'], array_values(array_unique($links)));
    }

    /**
     * M5a: the count mirrors what the action creates (two slots on each of the chosen weekdays).
     */
    public function test_addsession_count_matches_the_action(): void {
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $this->setUser($this->teacher);
        $data = $this->session_data((int) $this->teacher->id, false);
        $data->rangeend = $data->rangestart + 6 * DAYSECS;
        $data->sunday = 0;
        $data->saturday = 0;
        $expected = local\teacher\session_size::count_slots($data);
        $this->call_redirecting(fn() => scheduler_action_doaddsession($this->scheduler, $data, $url));
        $this->assertSame($expected, $this->count_slots($this->teacher));
        $this->assertGreaterThan(2, $expected);
    }

    /**
     * M5b: exclusivity must be positive when enabled, in the form and in the action; disabled it is not read.
     */
    public function test_addsession_exclusivity_must_be_positive(): void {
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $this->setUser($this->teacher);
        $data = $this->session_data((int) $this->teacher->id, false);
        $data->exclusivity = -1;

        $errors = $this->session_form()->validation((array) $data, []);
        $this->assertArrayHasKey('exclusivitygroup', $errors);
        $this->assert_refused('exclusivitypositive', fn() => scheduler_action_doaddsession($this->scheduler, $data, $url));
        $this->assertSame(0, $this->count_slots($this->teacher));

        // Control: switched off, the value is not read; positive is accepted.
        $data->exclusivityenable = 0;
        $this->assertArrayNotHasKey('exclusivitygroup', $this->session_form()->validation((array) $data, []));
        $data->exclusivityenable = 1;
        $data->exclusivity = 2;
        $this->assertArrayNotHasKey('exclusivitygroup', $this->session_form()->validation((array) $data, []));
    }

    /**
     * M3: "add session" stores the user as teacher unless they may schedule to other teachers.
     */
    public function test_addsession_teacher(): void {
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);

        $this->setUser($this->teacher);
        $this->call_redirecting(
            fn() => scheduler_action_doaddsession($this->scheduler, $this->session_data((int) $this->teacher2->id, false), $url)
        );
        $this->assertSame(0, $this->count_slots($this->teacher2));
        $this->assertSame(2, $this->count_slots($this->teacher));

        $this->setUser($this->editor);
        $this->call_redirecting(
            fn() => scheduler_action_doaddsession($this->scheduler, $this->session_data((int) $this->teacher2->id, false), $url)
        );
        $this->assertSame(2, $this->count_slots($this->teacher2));
    }

    /**
     * Without manage, neither "add session" nor the slot form creates a slot for the non-editing teacher; the
     * editing teacher's same requests create them.
     */
    public function test_adding_slots_needs_manage(): void {
        global $DB;
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/scheduler:manage', CAP_PROHIBIT, $roleid, $this->scheduler->get_context()->id, true);
        accesslib_clear_all_caches_for_unit_testing();

        $this->setUser($this->teacher);
        $this->assert_refused(
            'nopermissions',
            fn() => scheduler_action_doaddsession($this->scheduler, $this->session_data((int) $this->teacher->id, false), $url)
        );
        $this->assert_refused(
            'nopermissions',
            fn() => $this->slot_form()->save_slot(0, $this->slot_data((int) $this->teacher->id, (int) $this->student->id))
        );
        $this->assertSame(0, $DB->count_records('scheduler_slots', ['schedulerid' => $this->scheduler->id]));
        $this->assertSame(0, $DB->count_records('scheduler_appointment'));

        $this->setUser($this->editor);
        $this->call_redirecting(
            fn() => scheduler_action_doaddsession($this->scheduler, $this->session_data((int) $this->editor->id, false), $url)
        );
        $this->slot_form()->save_slot(0, $this->slot_data((int) $this->editor->id, (int) $this->student->id));
        $this->assertSame(3, $this->count_slots($this->editor));
    }

    /**
     * Without "force when overlap", "add session" keeps the user's own conflicting slot and adds none in its place;
     * with it, the empty conflicting slot is replaced.
     */
    public function test_addsession_without_force_keeps_conflicting_slot(): void {
        global $DB;
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $tenoclock = usergetmidnight(time() + DAYSECS) + 10 * HOURSECS;
        $existing = $this->make_slot((int) $this->teacher->id, $tenoclock);

        $this->setUser($this->teacher);
        $this->call_redirecting(
            fn() => scheduler_action_doaddsession($this->scheduler, $this->session_data((int) $this->teacher->id, false), $url)
        );
        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $existing->id]));
        $this->assertSame(2, $this->count_slots($this->teacher));

        $this->call_redirecting(
            fn() => scheduler_action_doaddsession($this->scheduler, $this->session_data((int) $this->teacher->id, true), $url)
        );
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $existing->id]));
    }

    /**
     * M3: "force when overlap" never deletes a slot the user may not edit.
     */
    public function test_addsession_force_deletes_only_editable(): void {
        global $DB;
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $tenoclock = usergetmidnight(time() + DAYSECS) + 10 * HOURSECS;
        $this->allow('mod/scheduler:canscheduletootherteachers', 'teacher');

        $existing = $this->make_slot((int) $this->teacher2->id, $tenoclock);
        $this->setUser($this->teacher);
        $this->call_redirecting(
            fn() => scheduler_action_doaddsession($this->scheduler, $this->session_data((int) $this->teacher2->id, true), $url)
        );
        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $existing->id]));
        $this->assertSame(2, $this->count_slots($this->teacher2));

        $this->setUser($this->editor);
        $this->call_redirecting(
            fn() => scheduler_action_doaddsession($this->scheduler, $this->session_data((int) $this->teacher2->id, true), $url)
        );
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $existing->id]));
    }

    /**
     * A slot form bound to the test scheduler.
     *
     * @param int $slotid
     * @return \scheduler_editslot_form
     */
    private function slot_form(int $slotid = 0): \scheduler_editslot_form {
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $customdata = $slotid ? ['slotid' => $slotid] : null;
        return new \scheduler_editslot_form($url, $this->scheduler, $this->scheduler->get_cm(), '', $customdata);
    }

    /**
     * Form data of a slot with one new appointment.
     *
     * @param int $teacherid
     * @param int $studentid
     * @param int $bookinggroupid
     * @return \stdClass
     */
    private function slot_data(int $teacherid, int $studentid, int $bookinggroupid = 0): \stdClass {
        return (object) [
            'starttime' => time() + 2 * DAYSECS,
            'duration' => 15,
            'exclusivityenable' => 1,
            'exclusivity' => 1,
            'teacherid' => $teacherid,
            'appointmentlocation' => '',
            'visibility' => $this->scheduler->visibility,
            'meetingurl' => '',
            'hideuntil' => time(),
            'emaildate' => 0,
            'notes_editor' => self::editor(),
            'bookinggroupid' => $bookinggroupid,
            'appointment_repeats' => 1,
            'deletestudent' => [0],
            'appointid' => [0],
            'studentid' => [$studentid],
            'grade' => [-1],
            'appointmentnote_editor' => [self::editor()],
            'teachernote_editor' => [self::editor()],
        ];
    }

    /**
     * M3 and M5: save_slot() forces the teacher, refuses a student or group the teacher is not offered, and
     * writes nothing when it refuses.
     */
    public function test_save_slot(): void {
        global $DB;
        $this->setUser($this->teacher);
        $form = $this->slot_form();

        $this->assert_refused(
            'invaliduser',
            fn() => $form->save_slot(0, $this->slot_data((int) $this->teacher->id, (int) $this->outsider->id))
        );
        $foreigngroup = $this->getDataGenerator()->create_group(['courseid' => $this->getDataGenerator()->create_course()->id]);
        $this->assert_refused(
            'invalidgroupid',
            fn() => $form->save_slot(
                0,
                $this->slot_data((int) $this->teacher->id, (int) $this->student->id, (int) $foreigngroup->id)
            )
        );
        $this->assertSame(0, $DB->count_records('scheduler_slots', ['schedulerid' => $this->scheduler->id]));
        $this->assertSame(0, $DB->count_records('scheduler_appointment'));

        $slot = $form->save_slot(0, $this->slot_data((int) $this->teacher2->id, (int) $this->student->id));
        $this->assertSame((int) $this->teacher->id, (int) $slot->teacherid);
        $this->assertSame(1, $slot->get_appointment_count());

        // Updating: the teacher of an existing slot stays without canscheduletootherteachers.
        $data = $this->slot_data((int) $this->teacher2->id, 0);
        $saved = $this->slot_form((int) $slot->id)->save_slot((int) $slot->id, $data);
        $this->assertSame((int) $this->teacher->id, (int) $saved->teacherid);

        $this->setUser($this->editor);
        $slot = $this->slot_form()->save_slot(0, $this->slot_data((int) $this->teacher2->id, (int) $this->student->id));
        $this->assertSame((int) $this->teacher2->id, (int) $slot->teacherid);
    }

    /**
     * save_slot() refuses a slot the user may not edit and an appointment id of another slot, writing nothing; the
     * same save of the user's own slot with its own appointment is accepted.
     */
    public function test_save_slot_refuses_foreign_slot_and_appointment(): void {
        global $DB;
        $other = $this->make_slot((int) $this->teacher2->id, time() + 3 * DAYSECS, [(int) $this->student->id]);
        $own = $this->make_slot((int) $this->teacher->id, time() + 4 * DAYSECS, [(int) $this->student2->id]);
        $otherapp = $other->get_appointments()[0];
        $ownapp = $own->get_appointments()[0];
        $before = $DB->get_records('scheduler_slots', null, 'id');
        $beforeapps = $DB->get_records('scheduler_appointment', null, 'id');

        $this->setUser($this->teacher);
        $data = $this->slot_data((int) $this->teacher->id, (int) $this->student->id);
        $data->appointid = [(int) $otherapp->id];
        $this->assert_refused('nopermissions', fn() => $this->slot_form((int) $other->id)->save_slot((int) $other->id, $data));

        $data = $this->slot_data((int) $this->teacher->id, (int) $this->student->id);
        $data->appointid = [(int) $otherapp->id];
        $this->assert_refused('invalidrecord', fn() => $this->slot_form((int) $own->id)->save_slot((int) $own->id, $data));
        $this->assertEquals($before, $DB->get_records('scheduler_slots', null, 'id'));
        $this->assertEquals($beforeapps, $DB->get_records('scheduler_appointment', null, 'id'));

        // Control: the teacher's own slot with its own appointment is saved.
        $data = $this->slot_data((int) $this->teacher->id, (int) $this->student2->id);
        $data->appointid = [(int) $ownapp->id];
        $data->duration = 45;
        $this->slot_form((int) $own->id)->save_slot((int) $own->id, $data);
        $this->assertSame(45, (int) $DB->get_field('scheduler_slots', 'duration', ['id' => $own->id]));
        $this->assertSame((int) $other->id, (int) $DB->get_field('scheduler_appointment', 'slotid', ['id' => $otherapp->id]));
    }

    /**
     * M5: in the slot form a student the teacher is not offered is a validation error on that row.
     */
    public function test_slot_form_validation_refuses_unknown_student(): void {
        $this->setUser($this->teacher);
        $data = [
            'starttime' => time() + DAYSECS,
            'duration' => 15,
            'exclusivityenable' => 1,
            'exclusivity' => 1,
            'teacherid' => $this->teacher->id,
            'meetingurl' => '',
            'ignoreconflicts' => 1,
            'appointment_repeats' => 1,
            'appointid' => [0],
            'deletestudent' => [0],
            'studentid' => [$this->outsider->id],
        ];
        $errors = $this->slot_form()->validation($data, []);
        $this->assertArrayHasKey('studgroup[0]', $errors);

        $data['studentid'] = [$this->student->id];
        $errors = $this->slot_form()->validation($data, []);
        $this->assertArrayNotHasKey('studgroup[0]', $errors);
    }

    /**
     * The slot form checks conflicts for the teacher the slot will be stored with: a teacher who may not schedule
     * for others and posts another teacher's id is warned about their own conflicting slot, never told about the
     * other teacher's.
     */
    public function test_slot_form_validation_checks_the_resolved_teacher(): void {
        $start = time() + 3 * DAYSECS;
        $this->make_slot((int) $this->teacher2->id, $start);
        $data = [
            'starttime' => $start,
            'duration' => 15,
            'exclusivityenable' => 1,
            'exclusivity' => 1,
            'teacherid' => $this->teacher2->id,
            'meetingurl' => '',
            'appointment_repeats' => 1,
            'appointid' => [0],
            'deletestudent' => [0],
            'studentid' => [0],
        ];

        $this->setUser($this->teacher);
        $this->assertArrayNotHasKey('starttime', $this->slot_form()->validation($data, []));

        $this->make_slot((int) $this->teacher->id, $start);
        $this->assertArrayHasKey('starttime', $this->slot_form()->validation($data, []));
    }

    /**
     * Low: the note files of a new slot are stored under the new slot's id.
     */
    public function test_save_slot_new_slot_note_files(): void {
        $this->setUser($this->teacher);
        $data = $this->slot_data((int) $this->teacher->id, (int) $this->student->id);
        $usercontext = \context_user::instance($this->teacher->id);
        get_file_storage()->create_file_from_string([
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $data->notes_editor['itemid'],
            'filepath' => '/',
            'filename' => 'agenda.txt',
        ], 'agenda');

        $slot = $this->slot_form()->save_slot(0, $data);
        $fs = get_file_storage();
        $contextid = $this->scheduler->get_context()->id;
        $this->assertCount(1, $fs->get_area_files($contextid, 'mod_scheduler', 'slotnote', $slot->id, 'id', false));
        $this->assertCount(0, $fs->get_area_files($contextid, 'mod_scheduler', 'slotnote', 0, 'id', false));
    }

    /**
     * Form data of the appointment form.
     *
     * @param int $distribute the posted "distribute to the other appointments" value
     * @return \stdClass
     */
    private static function appointment_data(int $distribute = 1): \stdClass {
        return (object) [
            'attended' => 1,
            'grade' => 7,
            'appointmentnote_editor' => self::editor('new note'),
            'teachernote_editor' => self::editor('new confidential'),
            'distribute' => $distribute,
        ];
    }

    /**
     * Save the appointment form as the current user.
     *
     * @param model\appointment $appointment
     * @param int $distribute the posted "distribute to the other appointments" value
     */
    private function save_appointment(model\appointment $appointment, int $distribute = 1): void {
        global $USER;
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $USER->id);
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $form = new \scheduler_editappointment_form($appointment, $url, $permissions, true);
        $form->save_appointment_data(self::appointment_data($distribute), $appointment);
    }

    /**
     * Read an appointment row.
     *
     * @param int $id
     * @return \stdClass
     */
    private static function app(int $id): \stdClass {
        global $DB;
        return $DB->get_record('scheduler_appointment', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * M8: a viewer who may see another teacher's appointment but edit none of it writes nothing.
     */
    public function test_save_appointment_writes_only_editable_fields(): void {
        global $DB;
        $this->allow('mod/scheduler:canseeotherteachersbooking', 'teacher');
        $students = [(int) $this->student->id, (int) $this->student2->id];
        $slot = $this->make_slot((int) $this->teacher2->id, time() + DAYSECS, $students);
        [$first, $second] = array_values($slot->get_appointments());
        // Distinct stored grades: a distribution the user may not make would copy the first one's over the second.
        $grades = [(int) $first->id => 3, (int) $second->id => 5];
        foreach ($grades as $appid => $grade) {
            $DB->set_field('scheduler_appointment', 'grade', $grade, ['id' => $appid]);
        }
        [, $first] = $this->scheduler->get_slot_appointment($first->id);

        $this->setUser($this->teacher);
        $this->save_appointment($first);
        foreach ([$first, $second] as $app) {
            $row = self::app((int) $app->id);
            $this->assertSame(0, (int) $row->attended);
            $this->assertSame($grades[(int) $app->id], (int) $row->grade);
            $this->assertSame('note of ' . $row->studentid, $row->appointmentnote);
            $this->assertSame('confidential of ' . $row->studentid, $row->teachernote);
        }

        // With editallgrades only, the grade is written and distributed; attendance and notes are not.
        $this->allow('mod/scheduler:editallgrades', 'teacher');
        $this->setUser($this->teacher);
        [, $first] = $this->scheduler->get_slot_appointment($first->id);
        $this->save_appointment($first);
        foreach ([$first, $second] as $app) {
            $row = self::app((int) $app->id);
            $this->assertSame(7, (int) $row->grade);
            $this->assertSame(0, (int) $row->attended);
            $this->assertSame('note of ' . $row->studentid, $row->appointmentnote);
            $this->assertSame('confidential of ' . $row->studentid, $row->teachernote);
        }

        // Control: the editing teacher writes every field and distributes the notes.
        $this->setUser($this->editor);
        [, $first] = $this->scheduler->get_slot_appointment($first->id);
        $this->save_appointment($first);
        $row = self::app((int) $first->id);
        $this->assertSame(1, (int) $row->attended);
        $this->assertSame('new note', $row->appointmentnote);
        $row = self::app((int) $second->id);
        $this->assertSame('new note', $row->appointmentnote);
        $this->assertSame('new confidential', $row->teachernote);
        $this->assertSame(0, (int) $row->attended);
    }

    /**
     * A posted "distribute" of 0 writes the edited appointment only; the other appointments of the slot keep their
     * notes and grade.
     */
    public function test_save_appointment_distributes_only_when_asked(): void {
        global $DB;
        $students = [(int) $this->student->id, (int) $this->student2->id];
        $slot = $this->make_slot((int) $this->editor->id, time() + DAYSECS, $students);
        [$first, $second] = array_values($slot->get_appointments());
        $DB->set_field('scheduler_appointment', 'grade', 5, ['id' => $second->id]);

        $this->setUser($this->editor);
        [, $first] = $this->scheduler->get_slot_appointment($first->id);
        $this->save_appointment($first, 0);
        $this->assertSame('new note', self::app((int) $first->id)->appointmentnote);
        $row = self::app((int) $second->id);
        $this->assertSame('note of ' . $row->studentid, $row->appointmentnote);
        $this->assertSame('confidential of ' . $row->studentid, $row->teachernote);
        $this->assertSame(5, (int) $row->grade);

        [, $first] = $this->scheduler->get_slot_appointment($first->id);
        $this->save_appointment($first, 1);
        $row = self::app((int) $second->id);
        $this->assertSame('new note', $row->appointmentnote);
        $this->assertSame(7, (int) $row->grade);
    }

    /**
     * The message form shows each recipient's name as text, and their email addresses only when it is told to,
     * whatever the site setting says.
     */
    public function test_message_form_names_and_emails(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/scheduler/message_form.php');
        set_config('showemailplain', 1, 'mod_scheduler');
        $recipient = $this->getDataGenerator()->create_user(['lastname' => 'Name', 'email' => 'bold.name@example.com']);
        // Stored directly: the user API cleans markup out of a name, an external source may not.
        $DB->set_field('user', 'firstname', '<b>Bold</b>', ['id' => $recipient->id]);
        $recipient = $DB->get_record('user', ['id' => $recipient->id]);
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $this->setUser($this->teacher);

        $html = (new \scheduler_message_form($url, $this->scheduler, [
            'recipients' => [$recipient->id => $recipient],
            'showemails' => false,
        ]))->render();
        $this->assertStringNotContainsString('<b>Bold</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt; Name', $html);
        $this->assertStringNotContainsString('bold.name@example.com', $html);

        $html = (new \scheduler_message_form($url, $this->scheduler, [
            'recipients' => [$recipient->id => $recipient],
            'showemails' => true,
        ]))->render();
        $this->assertStringContainsString('bold.name@example.com', $html);
    }
}
