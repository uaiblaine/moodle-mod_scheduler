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
 * Tests of the scheduler's capability reads against an enrolment that has lapsed, and of the slot teacher's edits.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use mod_scheduler\model\appointment;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\permissions_manager;
use mod_scheduler\permission\scheduler_permissions;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A course role left behind by a suspended or ended enrolment grants nothing; a role held without an enrolment does.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(permissions_manager::class)]
#[CoversClass(scheduler_permissions::class)]
final class permission_lapsed_enrolment_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var scheduler The scheduler. */
    private scheduler $scheduler;

    /** @var \stdClass A non-editing teacher of the course, teacher of the slot. */
    private \stdClass $teacher;

    /** @var \stdClass A student of the course, booked in the slot. */
    private \stdClass $student;

    /** @var slot The slot of the teacher. */
    private slot $slot;

    /** @var appointment The student's appointment in the slot. */
    private appointment $app;

    /**
     * A course with a scheduler, one slot of a non-editing teacher booked by a student.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();

        $dg = $this->getDataGenerator();
        $this->course = $dg->create_course();
        $this->teacher = $dg->create_user();
        $this->student = $dg->create_user();
        $dg->enrol_user($this->teacher->id, $this->course->id, 'teacher');
        $dg->enrol_user($this->student->id, $this->course->id, 'student');

        $rec = $dg->create_module('scheduler', ['course' => $this->course->id], [
            'slottimes' => [time() + DAYSECS],
            'slotteachers' => [$this->teacher->id],
            'slotstudents' => [[$this->student->id]],
        ]);
        $this->scheduler = scheduler::load_by_id((int) $rec->id);
        $slotid = $DB->get_field('scheduler_slots', 'id', ['schedulerid' => $rec->id], MUST_EXIST);
        $this->slot = $this->scheduler->get_slot($slotid);
        $this->app = array_values($this->slot->get_appointments())[0];
    }

    /**
     * The ways an enrolment lapses while its role assignment stays.
     *
     * @return array
     */
    public static function lapse_provider(): array {
        return [
            'suspended' => ['status', ENROL_USER_SUSPENDED],
            'ended' => ['timeend', 1],
        ];
    }

    /**
     * Make one user's enrolment in the course lapse.
     *
     * @param int $userid The user.
     * @param string $field The user_enrolments field to change.
     * @param int $value The value that makes the enrolment inactive.
     */
    private function lapse(int $userid, string $field, int $value): void {
        global $DB;

        $DB->set_field('user_enrolments', $field, $value, ['userid' => $userid]);
        if ($field === 'timeend') {
            $DB->set_field('user_enrolments', 'timestart', 0, ['userid' => $userid]);
        }
    }

    /**
     * A teacher whose enrolment lapsed keeps the role assignment but loses every scheduler power.
     *
     * @param string $field The user_enrolments field to change.
     * @param int $value The value that makes the enrolment inactive.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lapse_provider')]
    public function test_teacher_with_lapsed_enrolment_holds_nothing(string $field, int $value): void {
        $context = $this->scheduler->get_context();

        // Control: active, the teacher edits their slot and its appointment.
        $p = new scheduler_permissions($context, (int) $this->teacher->id);
        $this->assertTrue($p->can_edit_own_slots());
        $this->assertTrue($p->can_edit_slot($this->slot));
        $this->assertTrue($p->can_edit_attended($this->app));
        $this->assertTrue($p->teacher_can_see_slot($this->slot));

        $this->lapse((int) $this->teacher->id, $field, $value);

        // The role is still there: core's has_capability() still answers yes.
        $this->assertTrue(has_capability('mod/scheduler:manage', $context, $this->teacher->id));

        $p = new scheduler_permissions($context, (int) $this->teacher->id);
        $this->assertFalse($p->can_edit_own_slots());
        $this->assertFalse($p->can_edit_slot($this->slot));
        $this->assertFalse($p->can_edit_attended($this->app));
        $this->assertFalse($p->can_edit_grade($this->app));
        $this->assertFalse($p->can_edit_notes($this->app));
        $this->assertFalse($p->teacher_can_see_slot($this->slot));
        $this->assertFalse($p->can_see_appointment($this->app));
        $this->assertFalse(permissions_manager::holds('mod/scheduler:manage', $context, (int) $this->teacher->id));
    }

    /**
     * A student whose enrolment lapsed may no longer book nor see their appointment as a student.
     *
     * @param string $field The user_enrolments field to change.
     * @param int $value The value that makes the enrolment inactive.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lapse_provider')]
    public function test_student_with_lapsed_enrolment_holds_nothing(string $field, int $value): void {
        $context = $this->scheduler->get_context();

        $this->assertTrue(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $this->student->id));
        $p = new scheduler_permissions($context, (int) $this->student->id);
        $this->assertTrue($p->can_see_appointment($this->app));

        $this->lapse((int) $this->student->id, $field, $value);

        $this->assertTrue(has_capability('mod/scheduler:appoint', $context, $this->student->id));
        $this->assertFalse(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $this->student->id));
        $p = new scheduler_permissions($context, (int) $this->student->id);
        $this->assertFalse($p->can_see_appointment($this->app));
    }

    /**
     * The require form throws for a lapsed user and passes for an active one.
     */
    public function test_require_holds(): void {
        $context = $this->scheduler->get_context();

        permissions_manager::require_holds('mod/scheduler:appoint', $context, (int) $this->student->id);

        $this->lapse((int) $this->student->id, 'status', ENROL_USER_SUSPENDED);
        $this->expectException(\required_capability_exception::class);
        permissions_manager::require_holds('mod/scheduler:appoint', $context, (int) $this->student->id);
    }

    /**
     * A user never enrolled in the course keeps what a category role gives them.
     */
    public function test_category_role_without_enrolment_still_holds(): void {
        $dg = $this->getDataGenerator();
        $coordinator = $dg->create_user();
        $roleid = $dg->create_role();
        assign_capability('mod/scheduler:manageallappointments', CAP_ALLOW, $roleid, \context_system::instance()->id);
        $category = \context_coursecat::instance((int) $this->course->category);
        role_assign($roleid, $coordinator->id, $category->id);

        $p = new scheduler_permissions($this->scheduler->get_context(), (int) $coordinator->id);

        $this->assertTrue($p->can_edit_slot($this->slot));
        $this->assertTrue($p->can_edit_attended($this->app));
    }

    /**
     * A system-level grant does not outlive a lapsed enrolment while the user has switched role in the course:
     * the switched role decides there. Without the switch the same grant counts.
     */
    public function test_system_grant_does_not_survive_a_role_switch(): void {
        global $DB;

        $dg = $this->getDataGenerator();
        $auditor = $dg->create_user();
        $dg->enrol_user($auditor->id, $this->course->id, 'student');
        $roleid = $dg->create_role();
        assign_capability('mod/scheduler:appoint', CAP_ALLOW, $roleid, \context_system::instance()->id);
        role_assign($roleid, $auditor->id, \context_system::instance()->id);
        $this->lapse((int) $auditor->id, 'status', ENROL_USER_SUSPENDED);
        $context = $this->scheduler->get_context();

        $this->setUser($auditor);
        $this->assertTrue(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $auditor->id));

        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        role_switch($studentrole, \context_course::instance($this->course->id));
        $this->assertTrue(has_capability('mod/scheduler:appoint', $context));
        $this->assertFalse(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $auditor->id));
    }

    /**
     * A user who views the course without an enrolment (a role with moodle/course:view) keeps their powers when an
     * enrolment of theirs in the course is suspended: that enrolment is not what admits them. A suspended student
     * without that role holds nothing.
     */
    public function test_viewer_with_a_suspended_enrolment_still_holds(): void {
        $dg = $this->getDataGenerator();
        $coordinator = $dg->create_user();
        $dg->enrol_user($coordinator->id, $this->course->id, 'student');
        $roleid = $dg->create_role();
        $category = \context_coursecat::instance((int) $this->course->category);
        assign_capability('moodle/course:view', CAP_ALLOW, $roleid, \context_system::instance()->id);
        assign_capability('mod/scheduler:manageallappointments', CAP_ALLOW, $roleid, \context_system::instance()->id);
        role_assign($roleid, $coordinator->id, $category->id);
        $this->lapse((int) $coordinator->id, 'status', ENROL_USER_SUSPENDED);
        $this->lapse((int) $this->student->id, 'status', ENROL_USER_SUSPENDED);
        $context = $this->scheduler->get_context();

        $this->assertTrue(is_viewing(\context_course::instance($this->course->id), $coordinator->id));
        $this->assertTrue(
            permissions_manager::holds('mod/scheduler:manageallappointments', $context, (int) $coordinator->id)
        );
        $this->assertFalse(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $this->student->id));
    }

    /**
     * A system-level grant is kept by a user whose own enrolment in the course lapsed.
     */
    public function test_system_grant_survives_a_lapsed_enrolment(): void {
        $dg = $this->getDataGenerator();
        $auditor = $dg->create_user();
        $dg->enrol_user($auditor->id, $this->course->id, 'student');
        $roleid = $dg->create_role();
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_ALLOW, $roleid, \context_system::instance()->id);
        role_assign($roleid, $auditor->id, \context_system::instance()->id);
        $this->lapse((int) $auditor->id, 'status', ENROL_USER_SUSPENDED);

        $p = new scheduler_permissions($this->scheduler->get_context(), (int) $auditor->id);

        $this->assertTrue($p->can_see_all_slots());
    }

    /**
     * The slot's teacher without attend or manage (the role was edited, or they left the teaching role)
     * no longer marks attendance, grades or notes on their old slot.
     */
    public function test_slot_teacher_without_capability_cannot_edit_appointment(): void {
        global $DB;

        $context = $this->scheduler->get_context();
        $p = new scheduler_permissions($context, (int) $this->teacher->id);
        $this->assertTrue($p->can_edit_attended($this->app));
        $this->assertTrue($p->can_edit_grade($this->app));
        $this->assertTrue($p->can_edit_notes($this->app));

        // The teacher now holds only the student role in the course.
        $teacherrole = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $coursecontext = \context_course::instance((int) $this->course->id);
        role_unassign($teacherrole, $this->teacher->id, $coursecontext->id);
        role_assign($studentrole, $this->teacher->id, $coursecontext->id);

        $p = new scheduler_permissions($context, (int) $this->teacher->id);
        $this->assertFalse($p->can_edit_attended($this->app));
        $this->assertFalse($p->can_edit_grade($this->app));
        $this->assertFalse($p->can_edit_notes($this->app));
    }

    /**
     * A student whose enrolment lapsed and who enters the course as a guest (password-less guest access) holds
     * nothing; the same student with an active enrolment holds the student's capability.
     */
    public function test_lapsed_student_entering_as_guest_holds_nothing(): void {
        global $DB;

        $context = $this->scheduler->get_context();
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['courseid' => $this->course->id, 'enrol' => 'guest']);
        $DB->set_field('enrol', 'password', '', ['courseid' => $this->course->id, 'enrol' => 'guest']);

        // Control: active, the student holds the capability.
        $this->setUser($this->student);
        require_login($this->course, false, null, false, true);
        $this->assertTrue(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $this->student->id));

        $this->lapse((int) $this->student->id, 'status', ENROL_USER_SUSPENDED);
        $this->setUser(null);
        $this->setUser($this->student);
        require_login($this->course, false, null, false, true);

        // The course let them in as a guest, and the student role is still assigned.
        $this->assertTrue(is_guest(\context_course::instance($this->course->id), $this->student));
        $this->assertTrue(has_capability('mod/scheduler:appoint', $context));
        $this->assertFalse(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $this->student->id));
        $p = new scheduler_permissions($context, (int) $this->student->id);
        $this->assertFalse($p->can_see_appointment($this->app));
    }

    /**
     * With two enrolments in the course, an active one wins over a suspended one, as require_login() decides;
     * once both lapse, nothing is held.
     */
    public function test_an_active_enrolment_wins_over_a_suspended_one(): void {
        global $DB;

        $context = $this->scheduler->get_context();
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['courseid' => $this->course->id, 'enrol' => 'self']);
        $this->getDataGenerator()->enrol_user(
            $this->student->id,
            $this->course->id,
            'student',
            'self',
            0,
            0,
            ENROL_USER_SUSPENDED
        );

        $this->assertTrue(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $this->student->id));

        $this->lapse((int) $this->student->id, 'status', ENROL_USER_SUSPENDED);
        $this->assertFalse(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $this->student->id));
    }

    /**
     * On the site course everybody counts as enrolled, so a role on the front page grants what core grants.
     */
    public function test_site_course_follows_core(): void {
        global $DB;

        $dg = $this->getDataGenerator();
        $rec = $dg->create_module('scheduler', ['course' => SITEID]);
        $context = \context_module::instance($rec->cmid);
        $withrole = $dg->create_user();
        $without = $dg->create_user();
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        role_assign($studentrole, $withrole->id, \context_course::instance(SITEID)->id);

        $this->assertTrue(has_capability('mod/scheduler:appoint', $context, $withrole->id));
        $this->assertTrue(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $withrole->id));
        $this->assertSame(
            has_capability('mod/scheduler:appoint', $context, $without->id),
            permissions_manager::holds('mod/scheduler:appoint', $context, (int) $without->id)
        );
    }

    /**
     * A teacher with an active enrolment who switched to the student role holds what core says the switched
     * role holds.
     */
    public function test_role_switch_follows_core(): void {
        global $DB;

        $context = $this->scheduler->get_context();
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $this->setUser($this->teacher);
        $this->assertTrue(permissions_manager::holds('mod/scheduler:attend', $context, (int) $this->teacher->id));

        role_switch($studentrole, \context_course::instance($this->course->id));

        foreach (['mod/scheduler:attend', 'mod/scheduler:manage', 'mod/scheduler:appoint'] as $capability) {
            $this->assertSame(
                has_capability($capability, $context),
                permissions_manager::holds($capability, $context, (int) $this->teacher->id),
                $capability
            );
        }
        $this->assertFalse(permissions_manager::holds('mod/scheduler:attend', $context, (int) $this->teacher->id));
        $this->assertTrue(permissions_manager::holds('mod/scheduler:appoint', $context, (int) $this->teacher->id));
    }
}
