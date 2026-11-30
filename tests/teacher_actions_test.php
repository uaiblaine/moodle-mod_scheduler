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
 * Tests of the teacher's confirmed actions and of the checks of the teacher's form screens.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use mod_scheduler\local\teacher\rules;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\scheduler_permissions;

/**
 * Each action is entered through scheduler_teacher_action(), the function teacherview.controller.php runs for the
 * request, with its parameters in $_POST. A refusal by the non-editing teacher on another teacher's slot, or by a
 * user without the capability of the effect, asserts the error and that nothing changed, beside an accepted control.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('scheduler_teacher_action')]
#[CoversFunction('scheduler_teacher_require_screen')]
#[CoversFunction('scheduler_teacher_confirmation')]
#[CoversFunction('scheduler_teacher_is_confirmed')]
final class teacher_actions_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler under test */
    private $scheduler;
    /** @var \stdClass non-editing teacher: manage and attend, nothing over other teachers' slots */
    private $teacher;
    /** @var \stdClass second non-editing teacher */
    private $teacher2;
    /** @var \stdClass editing teacher: manageallappointments */
    private $editor;
    /** @var \stdClass a teacher-side viewer without manage: canseeotherteachersbooking only */
    private $viewer;
    /** @var \stdClass student */
    private $student;
    /** @var \stdClass second student */
    private $student2;
    /** @var \stdClass user of another course */
    private $outsider;

    /**
     * Load the controller and create the course, users and scheduler.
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
        $this->teacher = $gen->create_and_enrol($this->course, 'teacher');
        $this->teacher2 = $gen->create_and_enrol($this->course, 'teacher');
        $this->editor = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $this->student2 = $gen->create_and_enrol($this->course, 'student');
        $this->outsider = $gen->create_and_enrol($gen->create_course(), 'student');
        set_config('groupscheduling', 1, 'mod_scheduler');
        $instance = $gen->create_module('scheduler', ['course' => $this->course->id, 'bookingrouping' => 0]);
        $this->scheduler = scheduler::load_by_id($instance->id);

        $roleid = $gen->create_role(['shortname' => 'schedviewer']);
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_ALLOW, $roleid, \context_system::instance()->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->viewer = $gen->create_and_enrol($this->course, 'schedviewer');
        $this->assertFalse(has_capability('mod/scheduler:manage', $this->scheduler->get_context(), $this->viewer));
        $this->assertTrue(has_capability('mod/scheduler:manage', $this->scheduler->get_context(), $this->teacher));
        $this->assertFalse(has_capability('mod/scheduler:manageallappointments', $this->scheduler->get_context(), $this->teacher));

        $this->setUser($this->teacher);
        $this->load_controller();
    }

    /**
     * Load teacherview.controller.php for its functions, with the variables of the page that includes it; the
     * empty action performs nothing.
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
     * Create a future slot of a teacher with bookings.
     *
     * @param \stdClass $teacher
     * @param array $students users to book into it
     * @param int $exclusivity
     * @return slot
     */
    private function make_slot(\stdClass $teacher, array $students = [], int $exclusivity = 0): slot {
        $slot = new slot($this->scheduler);
        $slot->teacherid = $teacher->id;
        $slot->starttime = time() + DAYSECS;
        $slot->duration = 15;
        $slot->exclusivity = $exclusivity;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $this->scheduler->visibility;
        foreach ($students as $student) {
            $app = $slot->create_appointment();
            $app->studentid = $student->id;
            $app->attended = 0;
        }
        $slot->save();
        return $this->scheduler->get_slot($slot->id);
    }

    /**
     * Run an action as a user with the given request parameters.
     *
     * @param \stdClass $user
     * @param string $action
     * @param array $params posted parameters
     */
    private function act(\stdClass $user, string $action, array $params = []): void {
        $this->setUser($user);
        $_POST = $params + ['sesskey' => sesskey(), 'confirm' => 1];
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $user->id);
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        \scheduler_teacher_action($action, $this->scheduler, $permissions, $viewurl);
    }

    /**
     * Assert that an action is refused with an error code.
     *
     * @param string $errorcode
     * @param \stdClass $user
     * @param string $action
     * @param array $params
     */
    private function assert_refused(string $errorcode, \stdClass $user, string $action, array $params = []): void {
        try {
            $this->act($user, $action, $params);
            $this->fail("Expected the '{$errorcode}' refusal of {$action}");
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode, $action);
        }
    }

    /**
     * Assert that an action is accepted: it ends in its redirect.
     *
     * @param \stdClass $user
     * @param string $action
     * @param array $params
     */
    private function assert_accepted(\stdClass $user, string $action, array $params = []): void {
        try {
            $this->act($user, $action, $params);
            $this->fail("Expected {$action} to redirect");
        } catch (\moodle_exception $e) {
            $this->assertSame('redirecterrordetected', $e->errorcode, $action . ': ' . $e->getMessage());
        }
    }

    /**
     * Whether a slot row exists.
     *
     * @param slot $slot
     * @return bool
     */
    private static function exists(slot $slot): bool {
        global $DB;
        return $DB->record_exists('scheduler_slots', ['id' => $slot->id]);
    }

    /**
     * A slot's stored field.
     *
     * @param slot $slot
     * @param string $field
     * @return mixed
     */
    private static function field(slot $slot, string $field) {
        global $DB;
        return $DB->get_field('scheduler_slots', $field, ['id' => $slot->id]);
    }

    /**
     * Number of bookings of a slot.
     *
     * @param slot $slot
     * @return int
     */
    private static function bookings(slot $slot): int {
        global $DB;
        return $DB->count_records('scheduler_appointment', ['slotid' => $slot->id]);
    }

    /**
     * deleteslot: another teacher's slot is refused; the teacher's own is deleted.
     */
    public function test_deleteslot(): void {
        $other = $this->make_slot($this->teacher2);
        $own = $this->make_slot($this->teacher);

        $this->assert_refused('nopermissions', $this->teacher, 'deleteslot', ['slotid' => $other->id]);
        $this->assertTrue(self::exists($other));

        $this->assert_accepted($this->teacher, 'deleteslot', ['slotid' => $own->id]);
        $this->assertFalse(self::exists($own));
    }

    /**
     * deleteslots: one slot of another teacher refuses the whole list before any delete.
     */
    public function test_deleteslots(): void {
        $other = $this->make_slot($this->teacher2);
        $own = $this->make_slot($this->teacher);
        $own2 = $this->make_slot($this->teacher);

        $this->assert_refused('nopermissions', $this->teacher, 'deleteslots', ['items' => "{$own->id},{$other->id}"]);
        $this->assertTrue(self::exists($own));
        $this->assertTrue(self::exists($other));

        $this->assert_accepted($this->teacher, 'deleteslots', ['items' => "{$own->id},{$own2->id}"]);
        $this->assertFalse(self::exists($own));
        $this->assertFalse(self::exists($own2));
        $this->assertTrue(self::exists($other));
    }

    /**
     * saveseen: attendance in another teacher's slot is refused; the teacher's own is recorded.
     */
    public function test_saveseen(): void {
        global $DB;
        $other = $this->make_slot($this->teacher2, [$this->student]);
        $own = $this->make_slot($this->teacher, [$this->student]);
        $otherapp = $other->get_appointments()[0];
        $ownapp = $own->get_appointments()[0];

        $this->assert_refused('nopermissions', $this->teacher, 'saveseen', ['slotid' => $other->id, 'seen' => [$otherapp->id]]);
        $this->assertSame(0, (int) $DB->get_field('scheduler_appointment', 'attended', ['id' => $otherapp->id]));

        $this->assert_accepted($this->teacher, 'saveseen', ['slotid' => $own->id, 'seen' => [$ownapp->id]]);
        $this->assertSame(1, (int) $DB->get_field('scheduler_appointment', 'attended', ['id' => $ownapp->id]));
    }

    /**
     * revokeall: another teacher's bookings stay; the teacher's own slot is emptied.
     */
    public function test_revokeall(): void {
        $sink = $this->redirectMessages();
        $other = $this->make_slot($this->teacher2, [$this->student, $this->student2]);
        $own = $this->make_slot($this->teacher, [$this->student, $this->student2]);

        $this->assert_refused('nopermissions', $this->teacher, 'revokeall', ['slotid' => $other->id]);
        $this->assertSame(2, self::bookings($other));

        $this->assert_accepted($this->teacher, 'revokeall', ['slotid' => $own->id]);
        $this->assertSame(0, self::bookings($own));
        $sink->close();
    }

    /**
     * allowgroup: another teacher's slot stays exclusive; the teacher's own is opened.
     */
    public function test_allowgroup(): void {
        $other = $this->make_slot($this->teacher2, [], 1);
        $own = $this->make_slot($this->teacher, [], 1);

        $this->assert_refused('nopermissions', $this->teacher, 'allowgroup', ['slotid' => $other->id]);
        $this->assertSame(1, (int) self::field($other, 'exclusivity'));

        $this->assert_accepted($this->teacher, 'allowgroup', ['slotid' => $own->id]);
        $this->assertSame(0, (int) self::field($own, 'exclusivity'));
    }

    /**
     * forbidgroup: refused on another teacher's slot and on a slot with two bookings; the teacher's own slot with one
     * booking becomes exclusive.
     */
    public function test_forbidgroup(): void {
        $other = $this->make_slot($this->teacher2, [$this->student]);
        $full = $this->make_slot($this->teacher, [$this->student, $this->student2]);
        $own = $this->make_slot($this->teacher, [$this->student]);

        $this->assert_refused('nopermissions', $this->teacher, 'forbidgroup', ['slotid' => $other->id]);
        $this->assertSame(0, (int) self::field($other, 'exclusivity'));
        $this->assert_refused('exclusivityoverload', $this->teacher, 'forbidgroup', ['slotid' => $full->id]);
        $this->assertSame(0, (int) self::field($full, 'exclusivity'));

        $this->assert_accepted($this->teacher, 'forbidgroup', ['slotid' => $own->id]);
        $this->assertSame(1, (int) self::field($own, 'exclusivity'));
    }

    /**
     * forbidgroup counts the bookings in the database, not those loaded with the slot.
     */
    public function test_forbidgroup_counts_current_bookings(): void {
        global $DB;
        $own = $this->make_slot($this->teacher, [$this->student]);
        $rules = rules::for_current_user($this->scheduler);
        $loaded = $this->scheduler->get_slot($own->id);
        $this->assertSame(1, $loaded->get_appointment_count());

        // A booking lands after the slot was loaded.
        $DB->insert_record('scheduler_appointment', (object) [
            'slotid' => $own->id, 'studentid' => $this->student2->id, 'attended' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        try {
            $rules->require_forbidgroup_allowed($loaded);
            $this->fail('Expected the exclusivityoverload refusal');
        } catch (\moodle_exception $e) {
            $this->assertSame('exclusivityoverload', $e->errorcode);
        }
    }

    /**
     * L3a: a slot saved with a booking group gives the group's id only to the students who are members of it; the
     * others are booked as themselves, since members of the group may cancel the group's bookings.
     */
    public function test_save_slot_group_id_only_for_members(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->teacher->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $this->setUser($this->teacher);
        $editor = fn() => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()];
        $data = (object) [
            'starttime' => time() + 2 * DAYSECS,
            'duration' => 15,
            'exclusivityenable' => 1,
            'exclusivity' => 3,
            'teacherid' => $this->teacher->id,
            'appointmentlocation' => '',
            'visibility' => $this->scheduler->visibility,
            'meetingurl' => '',
            'hideuntil' => time(),
            'emaildate' => 0,
            'notes_editor' => $editor(),
            'bookinggroupid' => $group->id,
            'appointment_repeats' => 2,
            'deletestudent' => [0, 0],
            'appointid' => [0, 0],
            'studentid' => [$this->student->id, $this->student2->id],
            'grade' => [-1, -1],
            'appointmentnote_editor' => [$editor(), $editor()],
            'teachernote_editor' => [$editor(), $editor()],
        ];
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $slot = (new \scheduler_editslot_form($url, $this->scheduler, $this->scheduler->get_cm(), ''))->save_slot(0, $data);

        $groupids = $DB->get_records_menu('scheduler_appointment', ['slotid' => $slot->id], '', 'studentid, bookinggroupid');
        $this->assertSame((int) $group->id, (int) $groupids[$this->student->id], 'the member carries the group');
        $this->assertSame(0, (int) $groupids[$this->student2->id], 'a student outside the group does not');
    }

    /**
     * deleteall: refused without manageallappointments; the editing teacher deletes every slot.
     */
    public function test_deleteall(): void {
        $this->make_slot($this->teacher);
        $this->make_slot($this->teacher2, [$this->student]);

        $this->assert_refused('nopermissions', $this->teacher, 'deleteall');
        $this->assertSame(2, $this->count_slots());

        $this->assert_accepted($this->editor, 'deleteall');
        $this->assertSame(0, $this->count_slots());
    }

    /**
     * deleteallunused: refused without manageallappointments; the editing teacher deletes every empty slot.
     */
    public function test_deleteallunused(): void {
        $this->make_slot($this->teacher);
        $this->make_slot($this->teacher2);
        $booked = $this->make_slot($this->teacher2, [$this->student]);

        $this->assert_refused('nopermissions', $this->teacher, 'deleteallunused');
        $this->assertSame(3, $this->count_slots());

        $this->assert_accepted($this->editor, 'deleteallunused');
        $this->assertSame(1, $this->count_slots());
        $this->assertTrue(self::exists($booked));
    }

    /**
     * deleteunused: refused without manage; the teacher deletes only their own empty slots.
     */
    public function test_deleteunused(): void {
        $viewerslot = $this->make_slot($this->viewer);
        $ownempty = $this->make_slot($this->teacher);
        $ownbooked = $this->make_slot($this->teacher, [$this->student]);
        $otherempty = $this->make_slot($this->teacher2);

        $this->assert_refused('nopermissions', $this->viewer, 'deleteunused');
        $this->assertTrue(self::exists($viewerslot));

        $this->assert_accepted($this->teacher, 'deleteunused');
        $this->assertFalse(self::exists($ownempty));
        $this->assertTrue(self::exists($ownbooked));
        $this->assertTrue(self::exists($otherempty));
    }

    /**
     * deleteonlymine: refused without manage; the teacher deletes only their own slots.
     */
    public function test_deleteonlymine(): void {
        $viewerslot = $this->make_slot($this->viewer);
        $own = $this->make_slot($this->teacher, [$this->student]);
        $other = $this->make_slot($this->teacher2);

        $this->assert_refused('nopermissions', $this->viewer, 'deleteonlymine');
        $this->assertTrue(self::exists($viewerslot));

        $this->assert_accepted($this->teacher, 'deleteonlymine');
        $this->assertFalse(self::exists($own));
        $this->assertTrue(self::exists($other));
    }

    /**
     * markasseennow: refused without manage and for a user who is not a schedulable student; the teacher's
     * attended appointment with a student is created.
     */
    public function test_markasseennow(): void {
        global $DB;

        $this->assert_refused('nopermissions', $this->viewer, 'markasseennow', ['studentid' => $this->student->id]);
        $this->assert_refused('invaliduser', $this->teacher, 'markasseennow', ['studentid' => $this->outsider->id]);
        $this->assert_refused('invaliduser', $this->teacher, 'markasseennow', ['studentid' => $this->teacher2->id]);
        $this->assertSame(0, $this->count_slots());
        $this->assertSame(0, $DB->count_records('scheduler_appointment'));

        $this->assert_accepted($this->teacher, 'markasseennow', ['studentid' => $this->student->id]);
        $slot = $DB->get_record('scheduler_slots', ['schedulerid' => $this->scheduler->id], '*', MUST_EXIST);
        $this->assertSame((int) $this->teacher->id, (int) $slot->teacherid);
        $app = $DB->get_record('scheduler_appointment', ['slotid' => $slot->id], '*', MUST_EXIST);
        $this->assertSame((int) $this->student->id, (int) $app->studentid);
        $this->assertSame(1, (int) $app->attended);
    }

    /**
     * An action is refused without a valid session key.
     */
    public function test_action_requires_sesskey(): void {
        $own = $this->make_slot($this->teacher);
        $this->setUser($this->teacher);
        $_POST = ['slotid' => $own->id, 'sesskey' => 'wrong', 'confirm' => 1];
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $this->teacher->id);
        try {
            \scheduler_teacher_action('deleteslot', $this->scheduler, $permissions, new \moodle_url('/'));
            $this->fail('Expected the invalidsesskey refusal');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsesskey', $e->errorcode);
        }
        $this->assertTrue(self::exists($own));
    }

    /**
     * The destructive actions.
     *
     * @return array action name => [action name]
     */
    public static function destructive_provider(): array {
        $names = ['deleteslot', 'deleteslots', 'deleteall', 'deleteunused', 'deleteallunused', 'deleteonlymine', 'revokeall'];
        return array_combine($names, array_map(fn($name) => [$name], $names));
    }

    /**
     * What a destructive action changes: the slots and the bookings of the scheduler.
     *
     * @return int[] [slots, appointments]
     */
    private function destructive_state(): array {
        global $DB;
        return [
            $this->count_slots(),
            $DB->count_records_sql(
                'SELECT COUNT(a.id) FROM {scheduler_appointment} a JOIN {scheduler_slots} s ON s.id = a.slotid
                  WHERE s.schedulerid = ?',
                [$this->scheduler->id]
            ),
        ];
    }

    /**
     * A destructive action runs only on a POST that confirms it, with the session key: a request without the
     * confirmation, or confirming by query string, gets the confirmation page and changes nothing; a confirmation
     * without the key is refused; the confirmed POST with the key acts (the control).
     *
     * @param string $action
     */
    #[DataProvider('destructive_provider')]
    public function test_destructive_action_needs_a_server_side_confirmation(string $action): void {
        $own = $this->make_slot($this->teacher, [$this->student]);
        $own2 = $this->make_slot($this->teacher);
        $this->make_slot($this->teacher2, [$this->student2]);
        $actor = in_array($action, ['deleteall', 'deleteallunused'], true) ? $this->editor : $this->teacher;
        $params = [];
        if ($action === 'deleteslot' || $action === 'revokeall') {
            $params = ['slotid' => $own->id];
        } else if ($action === 'deleteslots') {
            $params = ['items' => "{$own->id},{$own2->id}"];
        }
        $before = $this->destructive_state();
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $actor->id);
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $this->setUser($actor);

        // A link: the parameters in the query string, even with the key and a confirm flag, never act.
        $_POST = [];
        $_GET = $params + ['what' => $action, 'confirm' => 1, 'sesskey' => sesskey()];
        $page = \scheduler_teacher_action($action, $this->scheduler, $permissions, $viewurl);
        $this->assertIsString($page, 'a GET gets the confirmation page');
        $this->assertStringContainsString('name="confirm" value="1"', $page);
        $this->assertStringContainsString('name="what" value="' . $action . '"', $page);
        $this->assertStringContainsString('name="sesskey"', $page);
        foreach ($params as $name => $value) {
            $this->assertStringContainsString('name="' . $name . '" value="' . $value . '"', $page);
        }
        $this->assertSame($before, $this->destructive_state());

        // A POST with the key that does not confirm.
        $_GET = [];
        $_POST = $params + ['sesskey' => sesskey()];
        $this->assertIsString(\scheduler_teacher_action($action, $this->scheduler, $permissions, $viewurl));
        $this->assertSame($before, $this->destructive_state());

        // A confirming POST with a wrong key.
        $_POST = $params + ['confirm' => 1, 'sesskey' => 'wrong'];
        try {
            \scheduler_teacher_action($action, $this->scheduler, $permissions, $viewurl);
            $this->fail('Expected the invalidsesskey refusal');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsesskey', $e->errorcode);
        }
        $this->assertSame($before, $this->destructive_state());

        // Control: the confirming POST with the key acts.
        $this->assert_accepted($actor, $action, $params);
        $this->assertNotSame($before, $this->destructive_state());
    }

    /**
     * The confirmation page names the action's own message and cancels back to the view.
     */
    public function test_confirmation_page_carries_the_message_and_a_cancel(): void {
        $this->setUser($this->teacher);
        $_GET = ['slotid' => 5];
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $page = \scheduler_teacher_confirmation('deleteslot', $viewurl);
        $this->assertStringContainsString(get_string('confirmdelete-one', 'scheduler'), $page);
        $this->assertStringContainsString('view.php', $page);
        $this->assertNull(\scheduler_teacher_confirmation('saveseen', $viewurl));
        $_GET = [];
    }

    /**
     * The actions that only open a form need no session key (their forms post their own); every state-changing
     * action does, and the list of them is the controller's switch.
     */
    public function test_only_state_changing_actions_need_a_session_key(): void {
        global $CFG;
        $this->setUser($this->teacher);
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $this->teacher->id);
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $_POST = [];
        $_GET = [];
        foreach (['addslot', 'addsession', 'updateslot', 'schedule', 'schedulegroup', 'sendmessage', 'view'] as $screen) {
            $this->assertNull(\scheduler_teacher_action($screen, $this->scheduler, $permissions, $viewurl), $screen);
        }
        // Control: each state-changing action refuses a request without the key.
        $changing = \scheduler_teacher_state_changing_actions();
        foreach ($changing as $action) {
            $_POST = ['confirm' => 1, 'slotid' => 1, 'items' => '1', 'studentid' => 1];
            try {
                \scheduler_teacher_action($action, $this->scheduler, $permissions, $viewurl);
                $this->fail("Expected the invalidsesskey refusal of {$action}");
            } catch (\moodle_exception $e) {
                $this->assertContains($e->errorcode, ['invalidsesskey', 'missingparam'], $action);
            }
        }
        // The list is the switch: every case of scheduler_teacher_action() is in it, and nothing else.
        $source = file_get_contents($CFG->dirroot . '/mod/scheduler/teacherview.controller.php');
        $body = substr($source, strpos($source, 'function scheduler_teacher_action('));
        preg_match_all("/^        case '(\\w+)':/m", $body, $cases);
        $this->assertEqualsCanonicalizing($cases[1], $changing);
    }

    /**
     * Count the slots of the test scheduler.
     *
     * @return int
     */
    private function count_slots(): int {
        global $DB;
        return $DB->count_records('scheduler_slots', ['schedulerid' => $this->scheduler->id]);
    }

    /**
     * Check a form screen as a user with the given request parameters.
     *
     * @param \stdClass $user
     * @param string $action
     * @param string $subaction
     * @param array $params
     * @return \stdClass
     */
    private function screen(\stdClass $user, string $action, string $subaction, array $params = []): \stdClass {
        $this->setUser($user);
        $_GET = $params;
        $_POST = [];
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $user->id);
        $rules = new rules($this->scheduler, $permissions, (int) $user->id);
        return \scheduler_teacher_require_screen($action, $subaction, $this->scheduler, $permissions, $rules);
    }

    /**
     * Assert that a screen is refused with an error code.
     *
     * @param string $errorcode
     * @param \stdClass $user
     * @param string $action
     * @param string $subaction
     * @param array $params
     */
    private function assert_screen_refused(
        string $errorcode,
        \stdClass $user,
        string $action,
        string $subaction,
        array $params = []
    ): void {
        try {
            $this->screen($user, $action, $subaction, $params);
            $this->fail("Expected the '{$errorcode}' refusal of the {$action} screen");
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode, $action);
        }
    }

    /**
     * addslot and addsession: only a user who may manage slots.
     */
    public function test_screen_add(): void {
        $this->assert_screen_refused('nopermissions', $this->viewer, 'addslot', '');
        $this->assert_screen_refused('nopermissions', $this->viewer, 'addsession', '');
        $this->assertIsObject($this->screen($this->teacher, 'addslot', ''));
        $this->assertIsObject($this->screen($this->teacher, 'addsession', ''));
    }

    /**
     * updateslot: the form of another teacher's slot is refused.
     */
    public function test_screen_updateslot(): void {
        $other = $this->make_slot($this->teacher2, [$this->student]);
        $own = $this->make_slot($this->teacher);

        $this->assert_screen_refused('nopermissions', $this->teacher, 'updateslot', '', ['slotid' => $other->id]);
        $screen = $this->screen($this->teacher, 'updateslot', '', ['slotid' => $own->id]);
        $this->assertSame((int) $own->id, (int) $screen->slot->id);
        $screen = $this->screen($this->editor, 'updateslot', '', ['slotid' => $other->id]);
        $this->assertSame((int) $other->id, (int) $screen->slot->id);
    }

    /**
     * schedule: a student the teacher may not schedule, another teacher's slot and a user without manage are refused.
     */
    public function test_screen_schedule(): void {
        $other = $this->make_slot($this->teacher2);
        $own = $this->make_slot($this->teacher);

        $this->assert_screen_refused('nopermissions', $this->viewer, 'schedule', '', ['studentid' => $this->student->id]);
        $this->assert_screen_refused('invaliduser', $this->teacher, 'schedule', '', ['studentid' => $this->outsider->id]);
        $this->assert_screen_refused(
            'nopermissions',
            $this->teacher,
            'schedule',
            'dochooseslot',
            ['studentid' => $this->student->id, 'slotid' => $other->id]
        );
        $this->assert_screen_refused(
            'invaliduser',
            $this->teacher,
            'schedule',
            'dochooseslot',
            ['studentid' => $this->outsider->id, 'slotid' => $own->id]
        );

        $params = ['studentid' => $this->student->id, 'slotid' => $own->id];
        $screen = $this->screen($this->teacher, 'schedule', 'dochooseslot', $params);
        $this->assertSame((int) $own->id, (int) $screen->slot->id);
        $this->assertSame((int) $this->student->id, (int) $screen->student->id);
    }

    /**
     * schedulegroup: a group the teacher may not schedule, another teacher's slot and a user without manage are
     * refused.
     */
    public function test_screen_schedulegroup(): void {
        $gen = $this->getDataGenerator();
        $mine = $gen->create_group(['courseid' => $this->course->id]);
        $notmine = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $mine->id, 'userid' => $this->teacher->id]);
        $gen->create_group_member(['groupid' => $mine->id, 'userid' => $this->student->id]);
        $gen->create_group_member(['groupid' => $mine->id, 'userid' => $this->teacher2->id]);
        $gen->create_group_member(['groupid' => $notmine->id, 'userid' => $this->student2->id]);
        $other = $this->make_slot($this->teacher2);
        $own = $this->make_slot($this->teacher);

        $this->assert_screen_refused('nopermissions', $this->viewer, 'schedulegroup', '', ['groupid' => $mine->id]);
        $this->assert_screen_refused('invalidgroupid', $this->teacher, 'schedulegroup', '', ['groupid' => $notmine->id]);
        $this->assert_screen_refused(
            'nopermissions',
            $this->teacher,
            'schedulegroup',
            'dochooseslot',
            ['groupid' => $mine->id, 'slotid' => $other->id]
        );

        $params = ['groupid' => $mine->id, 'slotid' => $own->id];
        $screen = $this->screen($this->teacher, 'schedulegroup', 'dochooseslot', $params);
        $this->assertSame((int) $mine->id, (int) $screen->group->id);
        // A member who may not book here is left out of the group's appointments.
        $this->assertSame([(int) $this->student->id], array_keys($screen->members));
    }

    /**
     * sendmessage: every recipient must be a student the teacher may schedule.
     */
    public function test_screen_sendmessage(): void {
        $params = ['recipients' => (string) $this->student->id];
        $this->assert_screen_refused('nopermissions', $this->viewer, 'sendmessage', '', $params);
        $this->assert_screen_refused(
            'invaliduser',
            $this->teacher,
            'sendmessage',
            '',
            ['recipients' => $this->student->id . ',' . $this->outsider->id]
        );

        $params = ['recipients' => $this->student->id . ',' . $this->student2->id];
        $screen = $this->screen($this->teacher, 'sendmessage', '', $params);
        $this->assertEqualsCanonicalizing(
            [(int) $this->student->id, (int) $this->student2->id],
            array_keys($screen->recipients)
        );
    }
}
