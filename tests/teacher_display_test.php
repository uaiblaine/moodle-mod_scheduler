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
 * Tests of what the teacher-side screens print: user fields, the appointment form, conflicts, export cells and the
 * overview of other courses.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use mod_scheduler\local\teacher\overview;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\scheduler_permissions;

/**
 * Display rules of the teacher side.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('scheduler_get_user_fields')]
#[CoversClass(\scheduler_editappointment_form::class)]
#[CoversClass(\mod_scheduler_renderer::class)]
#[CoversClass(\scheduler_export_field::class)]
#[CoversClass(overview::class)]
final class teacher_display_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler */
    private $scheduler;
    /** @var \stdClass non-editing teacher */
    private $teacher;
    /** @var \stdClass student */
    private $student;

    /**
     * Load the scripts and create a course with a scheduler.
     */
    protected function setUp(): void {
        global $CFG, $PAGE, $output;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/customlib.php');
        require_once($CFG->dirroot . '/mod/scheduler/renderable.php');
        require_once($CFG->dirroot . '/mod/scheduler/appointmentforms.php');
        require_once($CFG->dirroot . '/mod/scheduler/exportlib.php');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'teacher');
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $instance = $gen->create_module('scheduler', ['course' => $this->course->id, 'usenotes' => 3, 'grade' => 10]);
        $this->scheduler = scheduler::load_by_id($instance->id);

        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $PAGE->set_context($this->scheduler->get_context());
        $output = $PAGE->get_renderer('mod_scheduler');
    }

    /**
     * Create a future slot with bookings.
     *
     * @param scheduler $scheduler
     * @param \stdClass $teacher
     * @param array $students
     * @return slot
     */
    private function make_slot(scheduler $scheduler, \stdClass $teacher, array $students): slot {
        $slot = new slot($scheduler);
        $slot->teacherid = $teacher->id;
        $slot->starttime = time() + DAYSECS;
        $slot->duration = 15;
        $slot->exclusivity = 0;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $scheduler->visibility;
        $slot->notes = '<p>R&amp;D &lt;agenda&gt;</p>';
        $slot->notesformat = FORMAT_HTML;
        foreach ($students as $student) {
            $app = $slot->create_appointment();
            $app->studentid = $student->id;
            $app->appointmentnote = '<p>Tom &amp; Jerry</p>';
            $app->appointmentnoteformat = FORMAT_HTML;
            $app->teachernote = '<p>confidential remark</p>';
            $app->teachernoteformat = FORMAT_HTML;
        }
        $slot->save();
        return $scheduler->get_slot($slot->id);
    }

    /**
     * The email column of the student lists follows the site's identity fields, as core shows them.
     */
    public function test_user_fields_follow_identity(): void {
        global $DB;
        $context = $this->scheduler->get_context();
        $this->setUser($this->teacher);
        $this->assertTrue(has_capability('moodle/site:viewuseridentity', $context));

        set_config('showuseridentity', 'idnumber');
        $this->assertSame([], scheduler_get_user_fields($this->student, $context));

        set_config('showuseridentity', 'email');
        $fields = scheduler_get_user_fields($this->student, $context);
        $this->assertCount(1, $fields);
        $this->assertSame(get_string('email'), $fields[0]->title);

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('moodle/site:viewuseridentity', CAP_PROHIBIT, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertSame([], scheduler_get_user_fields($this->student, $context));
    }

    /**
     * Render the appointment form of an appointment as a user.
     *
     * @param \stdClass $user
     * @param model\appointment $app
     * @return string
     */
    private function render_appointment_form(\stdClass $user, model\appointment $app): string {
        $this->setUser($user);
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $user->id);
        $form = new \scheduler_editappointment_form($app, new \moodle_url('/mod/scheduler/view.php'), $permissions, false);
        $form->set_data($form->prepare_appointment_data($app));
        return $form->render();
    }

    /**
     * The confidential teacher note is not shown to the appointment's own student, even one holding a teacher-side
     * capability that opens the teacher screens.
     */
    public function test_appointment_form_hides_teacher_note_from_student(): void {
        global $DB;
        $slot = $this->make_slot($this->scheduler, $this->teacher, [$this->student]);
        $app = $slot->get_appointments()[0];
        $context = $this->scheduler->get_context();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('mod/scheduler:manage', CAP_ALLOW, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $permissions = new scheduler_permissions($context, $this->student->id);
        $this->assertTrue($permissions->can_see_appointment($app));
        $this->assertFalse($permissions->can_edit_notes($app));

        $html = $this->render_appointment_form($this->student, $app);
        $this->assertStringNotContainsString('confidential remark', $html);
        $this->assertStringContainsString('Tom &amp; Jerry', $html);

        // Control: a teacher who may see the slot but not edit its notes reads the note.
        $teacher2 = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $teacherid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_ALLOW, $teacherid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $html = $this->render_appointment_form($teacher2, $app);
        $this->assertStringContainsString('confidential remark', $html);
    }

    /**
     * The conflict list formats the names of other courses and schedulers.
     */
    public function test_conflict_list_formats_names(): void {
        global $PAGE;
        $cl = new \scheduler_conflict_list();
        $cl->add_conflicts([(object) [
            'starttime' => time(),
            'duration' => 15,
            'isself' => 0,
            'courseid' => $this->course->id,
            'courseshortname' => '<script>alert(1)</script>Short',
            'coursefullname' => 'Full',
            'schedulername' => 'Sched',
        ]]);
        $html = $PAGE->get_renderer('mod_scheduler')->render($cl);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('Short', $html);
    }

    /**
     * Export cells hold the plain text of notes, so the HTML canvas escapes their entities once.
     */
    public function test_export_notes_are_plain_text(): void {
        $slot = $this->make_slot($this->scheduler, $this->teacher, [$this->student]);
        $app = $slot->get_appointments()[0];

        $this->assertSame('R&D <agenda>', (new \slotnotes_field())->get_value($slot, null));
        $this->assertSame('Tom & Jerry', (new \scheduler_appointmentnote_field())->get_value($slot, $app));

        $canvas = new \scheduler_html_canvas();
        $canvas->write_string(0, 0, (new \slotnotes_field())->get_value($slot, null));
        $html = $canvas->as_html(0, false);
        $this->assertStringContainsString('R&amp;D &lt;agenda&gt;', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringNotContainsString('<agenda>', $html);
    }

    /**
     * The overview of other courses counts only an active enrolment: a suspended teacher with a system-level grant
     * loses the course's rows, and a lapsed teacher let in by guest access is refused by the capability rule.
     */
    public function test_overview_other_course_needs_active_enrolment(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $viewer = $gen->create_and_enrol($this->course, 'teacher');
        $sysrole = $gen->create_role(['shortname' => 'overviewer']);
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_ALLOW, $sysrole, \context_system::instance()->id);
        role_assign($sysrole, $viewer->id, \context_system::instance()->id);

        $other = $gen->create_course();
        $gen->enrol_user($viewer->id, $other->id, 'teacher');
        $gen->enrol_user($this->student->id, $other->id, 'student');
        $instance = $gen->create_module('scheduler', ['course' => $other->id]);
        $otherscheduler = scheduler::load_by_id($instance->id);
        $otherteacher = $gen->create_and_enrol($other, 'teacher');
        $otherslot = $this->make_slot($otherscheduler, $otherteacher, [$this->student]);
        accesslib_clear_all_caches_for_unit_testing();

        $rows = function () use ($viewer, $otherteacher): array {
            $this->setUser($viewer);
            $rows = overview::get_rows($this->scheduler, 'site', (int) $otherteacher->id, '', (int) $viewer->id);
            return array_map(fn($row) => (int) $row->sid, array_values($rows));
        };

        // Control: an active enrolment shows the row.
        $this->assertSame([(int) $otherslot->id], $rows());

        // Suspended: the system-level grant alone no longer opens the course.
        $manual = enrol_get_plugin('manual');
        $enrol = $DB->get_record('enrol', ['courseid' => $other->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $manual->update_user_enrol($enrol, $viewer->id, ENROL_USER_SUSPENDED);
        $this->assertSame([], $rows());

        // Guest access without a password lets the user into the course, so the decision is the capability's: the
        // system-level grant holds there, as on the activity's own page.
        $guest = $DB->get_record('enrol', ['courseid' => $other->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        enrol_get_plugin('guest')->update_status($guest, ENROL_INSTANCE_ENABLED);
        $this->assertSame([(int) $otherslot->id], $rows());

        // Without the system-level grant, the lapsed course role grants nothing even as a guest.
        role_unassign($sysrole, $viewer->id, \context_system::instance()->id);
        $teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        $systemid = \context_system::instance()->id;
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_ALLOW, $teacherrole, $systemid, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertSame([], $rows());
    }
}
