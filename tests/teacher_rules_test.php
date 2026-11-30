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
 * Tests of the teacher-side rules: which slots, teachers, students, groups and recipients a teacher may act on.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversClass;
use mod_scheduler\local\teacher\rules;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\scheduler_permissions;

/**
 * Tests of {@see rules}, run as the non-editing teacher, who holds manage and attend but not
 * manageallappointments, canscheduletootherteachers or canseeotherteachersbooking.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(rules::class)]
final class teacher_rules_test extends \advanced_testcase {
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
    /** @var \stdClass user enrolled in another course only */
    private $outsider;

    /**
     * Create a course with one scheduler, two non-editing teachers, an editing teacher and two students.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'teacher');
        $this->teacher2 = $gen->create_and_enrol($this->course, 'teacher');
        $this->editor = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $this->student2 = $gen->create_and_enrol($this->course, 'student');
        $othercourse = $gen->create_course();
        $this->outsider = $gen->create_and_enrol($othercourse, 'student');
        set_config('groupscheduling', 1, 'mod_scheduler');
        $this->scheduler = $this->make_scheduler(['bookingrouping' => 0]);
    }

    /**
     * Create a scheduler in the test course.
     *
     * @param array $record extra instance fields
     * @param array $options course module options, e.g. groupmode
     * @return scheduler
     */
    private function make_scheduler(array $record = [], array $options = []): scheduler {
        $instance = $this->getDataGenerator()->create_module(
            'scheduler',
            array_merge(['course' => $this->course->id], $record),
            $options
        );
        return scheduler::load_by_id($instance->id);
    }

    /**
     * Create a future slot.
     *
     * @param scheduler $scheduler
     * @param int $teacherid
     * @param int[] $studentids students to book into it
     * @return slot
     */
    private function make_slot(scheduler $scheduler, int $teacherid, array $studentids = []): slot {
        $slot = new slot($scheduler);
        $slot->teacherid = $teacherid;
        $slot->starttime = time() + DAYSECS;
        $slot->duration = 15;
        $slot->exclusivity = 0;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $scheduler->visibility;
        foreach ($studentids as $studentid) {
            $app = $slot->create_appointment();
            $app->studentid = $studentid;
        }
        $slot->save();
        return $scheduler->get_slot($slot->id);
    }

    /**
     * The rules of a user in the test scheduler.
     *
     * @param \stdClass $user
     * @param scheduler|null $scheduler defaults to the test scheduler
     * @return rules
     */
    private function rules_for(\stdClass $user, ?scheduler $scheduler = null): rules {
        $scheduler = $scheduler ?? $this->scheduler;
        $this->setUser($user);
        $permissions = new scheduler_permissions($scheduler->get_context(), $user->id);
        return new rules($scheduler, $permissions, (int) $user->id);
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
     * M1: "All appointments" is served only to a viewer who may see every teacher's slots.
     */
    public function test_resolve_subpage(): void {
        $this->assertSame('myappointments', $this->rules_for($this->teacher)->resolve_subpage('allappointments'));
        $this->assertSame('allappointments', $this->rules_for($this->editor)->resolve_subpage('allappointments'));
        $this->assertSame('myappointments', $this->rules_for($this->editor)->resolve_subpage('myappointments'));
        $this->assertSame('myappointments', $this->rules_for($this->editor)->resolve_subpage('anything'));
    }

    /**
     * M4: the form of another teacher's slot is refused to a teacher who may only edit their own.
     */
    public function test_require_editable_slot(): void {
        $other = $this->make_slot($this->scheduler, (int) $this->teacher2->id, [(int) $this->student->id]);
        $own = $this->make_slot($this->scheduler, (int) $this->teacher->id);

        $rules = $this->rules_for($this->teacher);
        $this->assert_refused('nopermissions', fn() => $rules->require_editable_slot($other));
        $rules->require_editable_slot($own);
        $this->rules_for($this->editor)->require_editable_slot($other);
    }

    /**
     * M3: without canscheduletootherteachers the posted teacher id is replaced by the user's own (new slot)
     * or the slot's current teacher (existing slot); with it, the id must be an available teacher.
     */
    public function test_resolve_slot_teacher(): void {
        $other = $this->make_slot($this->scheduler, (int) $this->teacher2->id);

        $rules = $this->rules_for($this->teacher);
        $this->assertSame((int) $this->teacher->id, $rules->resolve_slot_teacher($this->teacher2->id));
        $this->assertSame((int) $this->teacher->id, $rules->resolve_slot_teacher($this->outsider->id));

        $editor = $this->rules_for($this->editor);
        $this->assertSame((int) $this->teacher2->id, $editor->resolve_slot_teacher($this->teacher2->id));
        $this->assert_refused('invaliduser', fn() => $editor->resolve_slot_teacher($this->outsider->id));
        $this->assert_refused('invaliduser', fn() => $editor->resolve_slot_teacher($this->student->id));
        $this->assert_refused('invaliduser', fn() => $editor->resolve_slot_teacher(0));

        // Existing slot: the teacher stays unless a holder of the capability moves it to an available teacher.
        $this->assertSame((int) $this->teacher2->id, $editor->resolve_slot_teacher(0, $other));
        $this->assertSame((int) $this->teacher->id, $editor->resolve_slot_teacher($this->teacher->id, $other));
        $this->assert_refused('invaliduser', fn() => $editor->resolve_slot_teacher($this->outsider->id, $other));

        // A manager of every slot without canscheduletootherteachers keeps the slot's teacher.
        global $DB;
        $context = $this->scheduler->get_context();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/scheduler:canscheduletootherteachers', CAP_PROHIBIT, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $editor = $this->rules_for($this->editor);
        $this->assertSame((int) $this->teacher2->id, $editor->resolve_slot_teacher($this->editor->id, $other));
        $this->assertSame((int) $this->editor->id, $editor->resolve_slot_teacher($this->teacher2->id));
    }

    /**
     * The capabilities the rules read themselves count only while the enrolment is active: an editing teacher whose
     * enrolment is suspended keeps the role, but no longer schedules for another teacher.
     */
    public function test_lapsed_teacher_does_not_schedule_for_others(): void {
        global $DB;

        $this->assertSame((int) $this->teacher2->id, $this->rules_for($this->editor)->resolve_slot_teacher($this->teacher2->id));

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->editor->id]);
        $context = $this->scheduler->get_context();
        $this->assertTrue(has_capability('mod/scheduler:canscheduletootherteachers', $context, $this->editor->id));
        $rules = $this->rules_for($this->editor);
        $this->assertSame((int) $this->editor->id, $rules->resolve_slot_teacher($this->teacher2->id));
    }

    /**
     * Only a user who may manage slots may add them: the non-editing teacher without manage is refused, with manage
     * accepted.
     */
    public function test_require_can_add_slots(): void {
        global $DB;

        $this->rules_for($this->teacher)->require_can_add_slots();

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/scheduler:manage', CAP_PROHIBIT, $roleid, $this->scheduler->get_context()->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $rules = $this->rules_for($this->teacher);
        $this->assert_refused('nopermissions', fn() => $rules->require_can_add_slots());
    }

    /**
     * Once the full list is loaded, a check of given ids still answers only those ids.
     */
    public function test_find_schedulable_students_after_the_list_answers_the_ids_asked(): void {
        $rules = $this->rules_for($this->teacher);
        $this->assertCount(2, $rules->get_schedulable_students());

        $found = $rules->find_schedulable_students([$this->student2->id, $this->outsider->id]);
        $this->assertSame([(int) $this->student2->id], array_keys($found));
    }

    /**
     * In separate groups a teacher in no group lists no student to schedule; a teacher in a group lists that group's
     * students, the editing teacher every student.
     */
    public function test_teacher_in_no_group_lists_no_student(): void {
        $gen = $this->getDataGenerator();
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->teacher->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $separate = $this->make_scheduler([], ['groupmode' => SEPARATEGROUPS]);

        $this->assertSame([], $this->rules_for($this->teacher2, $separate)->get_schedulable_students());
        $this->assertSame(
            [(int) $this->student->id],
            array_keys($this->rules_for($this->teacher, $separate)->get_schedulable_students())
        );
        $this->assertCount(2, $this->rules_for($this->editor, $separate)->get_schedulable_students());
    }

    /**
     * M3: "force when overlap" deletes only slots the user may edit, and the conflict list shows only the conflicts
     * the user may see.
     */
    public function test_conflicts(): void {
        $otherslot = $this->make_slot($this->scheduler, (int) $this->teacher2->id);
        $ownslot = $this->make_slot($this->scheduler, (int) $this->teacher->id);
        $booked = $this->make_slot($this->scheduler, (int) $this->teacher->id, [(int) $this->student->id]);
        $otherscheduler = $this->make_scheduler();
        $elsewhere = $this->make_slot($otherscheduler, (int) $this->teacher2->id);

        $conflicts = $this->scheduler->get_conflicts(
            time() + DAYSECS,
            time() + DAYSECS + 600,
            0,
            0,
            SCHEDULER_ALL
        );
        $this->assertCount(4, $conflicts);

        $rules = $this->rules_for($this->teacher);
        $this->assertFalse($rules->can_resolve_conflicts([$conflicts[$otherslot->id]], true));
        $this->assertTrue($rules->can_resolve_conflicts([$conflicts[$ownslot->id]], true));
        $this->assertFalse($rules->can_resolve_conflicts([$conflicts[$ownslot->id]], false));
        $this->assertFalse($rules->can_resolve_conflicts([$conflicts[$booked->id]], true));
        $this->assertFalse($rules->can_resolve_conflicts([$conflicts[$elsewhere->id]], true));
        $this->assertTrue($this->rules_for($this->editor)->can_resolve_conflicts([$conflicts[$otherslot->id]], true));

        $visible = $this->rules_for($this->teacher)->visible_conflicts($conflicts);
        $this->assertEqualsCanonicalizing([$ownslot->id, $booked->id], array_keys($visible));
        $visible = $this->rules_for($this->editor)->visible_conflicts($conflicts);
        $this->assertEqualsCanonicalizing([$ownslot->id, $booked->id, $otherslot->id], array_keys($visible));

        // Scheduling for teacher 2: whoever may schedule for other teachers sees teacher 2's slots anywhere,
        // the non-editing teacher (who may not, so is never resolved to teacher 2) sees no more than before.
        $teacher2id = (int) $this->teacher2->id;
        $visible = $this->rules_for($this->editor)->visible_conflicts($conflicts, $teacher2id);
        $this->assertEqualsCanonicalizing([$ownslot->id, $booked->id, $otherslot->id, $elsewhere->id], array_keys($visible));
        $visible = $this->rules_for($this->teacher)->visible_conflicts($conflicts, $teacher2id);
        $this->assertEqualsCanonicalizing([$ownslot->id, $booked->id], array_keys($visible));
    }

    /**
     * M5: students are those of this activity; in separate groups, those of the teacher's groups.
     */
    public function test_require_schedulable_students(): void {
        $rules = $this->rules_for($this->teacher);
        $rules->require_schedulable_students([$this->student->id, $this->student2->id]);
        $this->assert_refused('invaliduser', fn() => $rules->require_schedulable_students([$this->outsider->id]));
        $this->assert_refused('invaliduser', fn() => $rules->require_schedulable_students([$this->teacher2->id]));
        $this->assert_refused('invaliduser', fn() => $rules->require_schedulable_students([0]));

        // A suspended enrolment takes the student off the list.
        $gen = $this->getDataGenerator();
        $suspended = $gen->create_and_enrol($this->course, 'student', null, 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $rules = $this->rules_for($this->teacher);
        $this->assert_refused('invaliduser', fn() => $rules->require_schedulable_students([$suspended->id]));

        $group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->teacher->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $separate = $this->make_scheduler([], ['groupmode' => SEPARATEGROUPS]);

        $rules = $this->rules_for($this->teacher, $separate);
        $rules->require_schedulable_students([$this->student->id]);
        $this->assert_refused('invaliduser', fn() => $rules->require_schedulable_students([$this->student2->id]));
        $this->rules_for($this->editor, $separate)->require_schedulable_students([$this->student2->id]);

        // A teacher in no group schedules nobody, without a warning from an empty group list.
        $this->assert_refused(
            'invaliduser',
            fn() => $this->rules_for($this->teacher2, $separate)->require_schedulable_students([$this->student->id])
        );
    }

    /**
     * M5: a group to schedule is one the teacher is offered: of this course, in the booking grouping, among the
     * teacher's own groups without accessallgroups, and only while group scheduling is enabled.
     */
    public function test_require_schedulable_group(): void {
        $gen = $this->getDataGenerator();
        $mine = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $mine->id, 'userid' => $this->teacher->id]);
        $notmine = $gen->create_group(['courseid' => $this->course->id]);
        $othercourse = $gen->create_course();
        $foreign = $gen->create_group(['courseid' => $othercourse->id]);
        $gen->create_group_member(['groupid' => $foreign->id, 'userid' => $this->outsider->id]);

        $rules = $this->rules_for($this->teacher);
        $this->assertSame((int) $mine->id, (int) $rules->require_schedulable_group((int) $mine->id)->id);
        $this->assert_refused('invalidgroupid', fn() => $rules->require_schedulable_group((int) $notmine->id));
        $this->assert_refused('invalidgroupid', fn() => $rules->require_schedulable_group((int) $foreign->id));
        $editor = $this->rules_for($this->editor);
        $this->assertSame((int) $notmine->id, (int) $editor->require_schedulable_group((int) $notmine->id)->id);
        $this->assert_refused(
            'invalidgroupid',
            fn() => $this->rules_for($this->editor)->require_schedulable_group((int) $foreign->id)
        );

        // Outside the booking grouping.
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $notmine->id]);
        $ingrouping = $this->make_scheduler(['bookingrouping' => $grouping->id]);
        $this->assert_refused(
            'invalidgroupid',
            fn() => $this->rules_for($this->editor, $ingrouping)->require_schedulable_group((int) $mine->id)
        );
        $this->rules_for($this->editor, $ingrouping)->require_schedulable_group((int) $notmine->id);

        // Group scheduling switched off in the activity.
        $off = $this->make_scheduler(['bookingrouping' => -1]);
        $editor = $this->rules_for($this->editor, $off);
        $this->assert_refused('invalidgroupid', fn() => $editor->require_schedulable_group((int) $notmine->id));

        // Members offered are the group's schedulable students only.
        $gen->create_group_member(['groupid' => $mine->id, 'userid' => $this->student->id]);
        $members = $this->rules_for($this->teacher)->get_schedulable_group_members((int) $mine->id);
        $this->assertSame([(int) $this->student->id], array_map('intval', array_keys($members)));
    }

    /**
     * M2: message recipients are students the teacher is offered; email addresses follow the identity rules.
     */
    public function test_message_recipients_and_email(): void {
        $rules = $this->rules_for($this->teacher);
        $recipients = $rules->require_message_recipients([$this->student->id, $this->student2->id, '']);
        $this->assertEqualsCanonicalizing(
            [(int) $this->student->id, (int) $this->student2->id],
            array_map('intval', array_keys($recipients))
        );
        $this->assert_refused(
            'invaliduser',
            fn() => $rules->require_message_recipients([$this->student->id, $this->outsider->id])
        );
        $this->assert_refused('invaliduser', fn() => $rules->require_message_recipients([$this->editor->id]));

        set_config('showemailplain', 1, 'mod_scheduler');
        set_config('showuseridentity', 'email');
        $this->assertTrue($this->rules_for($this->teacher)->can_show_recipient_emails());
        set_config('showuseridentity', 'idnumber');
        $this->assertFalse($this->rules_for($this->teacher)->can_show_recipient_emails());
        set_config('showuseridentity', 'email');
        set_config('showemailplain', 0, 'mod_scheduler');
        $this->assertFalse($this->rules_for($this->teacher)->can_show_recipient_emails());
    }

    /**
     * Low: a slot cannot be limited to one student while it holds several bookings.
     */
    public function test_require_forbidgroup_allowed(): void {
        $full = $this->make_slot($this->scheduler, (int) $this->teacher->id, [(int) $this->student->id, (int) $this->student2->id]);
        $single = $this->make_slot($this->scheduler, (int) $this->teacher->id, [(int) $this->student->id]);
        $other = $this->make_slot($this->scheduler, (int) $this->teacher2->id);

        $rules = $this->rules_for($this->teacher);
        $this->assert_refused('exclusivityoverload', fn() => $rules->require_forbidgroup_allowed($full));
        $this->assert_refused('nopermissions', fn() => $rules->require_forbidgroup_allowed($other));
        $rules->require_forbidgroup_allowed($single);
    }

    /**
     * M7: the other appointments of a student are those the viewer may see; teacher notes only on those slots.
     */
    public function test_visible_student_appointments(): void {
        $own = $this->make_slot($this->scheduler, (int) $this->teacher->id, [(int) $this->student->id]);
        $this->make_slot($this->scheduler, (int) $this->teacher2->id, [(int) $this->student->id]);
        $appointments = $this->scheduler->get_appointments_for_student($this->student->id);
        $this->assertCount(2, $appointments);

        $rules = $this->rules_for($this->teacher);
        $visible = $rules->visible_student_appointments($appointments);
        $this->assertCount(1, $visible);
        $this->assertSame((int) $own->id, (int) $visible[0]->get_slot()->id);
        foreach ($appointments as $app) {
            $this->assertSame((int) $app->get_slot()->teacherid === (int) $this->teacher->id, $rules->can_see_teacher_note($app));
        }

        $this->assertCount(2, $this->rules_for($this->editor)->visible_student_appointments($appointments));
    }

    /**
     * "Force when overlap" counts the bookings again when it resolves: a booking that landed after the conflicts were
     * listed keeps every slot, and the slots returned are freshly loaded.
     */
    public function test_resolve_conflicts_recounts_bookings(): void {
        global $DB;
        $ownslot = $this->make_slot($this->scheduler, (int) $this->teacher->id);
        $conflicts = $this->scheduler->get_conflicts(time() + DAYSECS, time() + DAYSECS + 600, 0, 0, SCHEDULER_ALL);
        $this->assertSame(0, (int) $conflicts[$ownslot->id]->numstudents);

        $rules = $this->rules_for($this->teacher);
        $slots = $rules->resolve_conflicts([$conflicts[$ownslot->id]], true);
        $this->assertSame([(int) $ownslot->id], array_map(fn($slot) => (int) $slot->id, $slots));

        $DB->insert_record('scheduler_appointment', (object) [
            'slotid' => $ownslot->id, 'studentid' => $this->student->id, 'attended' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->assertNull($rules->resolve_conflicts([$conflicts[$ownslot->id]], true));
        $this->assertFalse($rules->can_resolve_conflicts([$conflicts[$ownslot->id]], true));
    }

    /**
     * The check of given ids applies every rule of the full list: active enrolment, appoint, the activity's
     * availability and the teacher's groups; it agrees with the list on every user.
     */
    public function test_find_schedulable_students_matches_the_list(): void {
        $gen = $this->getDataGenerator();
        $suspended = $gen->create_and_enrol($this->course, 'student', null, 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $ended = $gen->create_and_enrol($this->course, 'student', null, 'manual', 0, time() - DAYSECS);
        $restricted = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $restricted->id, 'userid' => $this->student->id]);
        $availability = json_encode(\core_availability\tree::get_root_json(
            [\availability_group\condition::get_json((int) $restricted->id)]
        ));
        $limited = $this->make_scheduler([], ['availability' => $availability]);

        $ids = array_map(fn($u) => (int) $u->id, [
            $this->student, $this->student2, $this->teacher2, $this->outsider, $suspended, $ended,
        ]);
        foreach ([$this->scheduler, $limited] as $scheduler) {
            $expected = array_intersect($ids, array_keys($this->rules_for($this->teacher, $scheduler)->get_schedulable_students()));
            $found = array_keys($this->rules_for($this->teacher, $scheduler)->find_schedulable_students($ids));
            sort($expected);
            sort($found);
            $this->assertSame(array_values($expected), $found);
        }
        $this->assertSame(
            [(int) $this->student->id],
            array_keys($this->rules_for($this->teacher, $limited)->find_schedulable_students($ids))
        );
        $this->assertEqualsCanonicalizing(
            [(int) $this->student->id, (int) $this->student2->id],
            array_keys($this->rules_for($this->teacher)->find_schedulable_students($ids))
        );

        // In separate groups: the teacher's own groups only, nobody for a teacher in no group.
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->teacher->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $this->student2->id]);
        $separate = $this->make_scheduler([], ['groupmode' => SEPARATEGROUPS]);
        $found = $this->rules_for($this->teacher, $separate)->find_schedulable_students($ids);
        $this->assertSame([(int) $this->student2->id], array_keys($found));
        $this->assertSame([], $this->rules_for($this->teacher2, $separate)->find_schedulable_students($ids));
        $this->assertCount(2, $this->rules_for($this->editor, $separate)->find_schedulable_students($ids));
    }

    /**
     * The other students of a slot: to a teacher who may see the slot; to the appointment's own student only under
     * the student screen's rule.
     */
    public function test_can_see_other_students(): void {
        global $DB;
        $slot = $this->make_slot($this->scheduler, (int) $this->teacher->id, [(int) $this->student->id, (int) $this->student2->id]);
        $app = $slot->get_student_appointment($this->student->id);

        $this->assertTrue($this->rules_for($this->teacher)->can_see_other_students($app));
        $this->assertFalse($this->rules_for($this->teacher2)->can_see_other_students($app));

        $DB->set_field('scheduler_slots', 'visibility', SCHEDULER_VISIBILITY_ALL, ['id' => $slot->id]);
        $app = $this->scheduler->get_slot($slot->id)->get_student_appointment($this->student->id);
        $this->assertTrue($this->rules_for($this->student)->can_see_other_students($app));

        $DB->set_field('scheduler_slots', 'visibility', SCHEDULER_VISIBILITY_ANONYMOUS, ['id' => $slot->id]);
        $app = $this->scheduler->get_slot($slot->id)->get_student_appointment($this->student->id);
        $this->assertFalse($this->rules_for($this->student)->can_see_other_students($app));
        $this->assertTrue($this->rules_for($this->teacher)->can_see_other_students($app));

        $DB->set_field('scheduler_slots', 'visibility', SCHEDULER_VISIBILITY_SLOT, ['id' => $slot->id]);
        $app = $this->scheduler->get_slot($slot->id)->get_student_appointment($this->student->id);
        $this->assertTrue($this->rules_for($this->student)->can_see_other_students($app));
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        $contextid = $this->scheduler->get_context()->id;
        assign_capability('mod/scheduler:seeotherstudentsbooking', CAP_PROHIBIT, $roleid, $contextid, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse($this->rules_for($this->student)->can_see_other_students($app));
    }
}
