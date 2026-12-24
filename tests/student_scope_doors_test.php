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
 * Tests of the student scope of the doors that reach an appointment, in separate groups mode.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use mod_scheduler\local\teacher\rules;
use mod_scheduler\model\appointment;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\scheduler_permissions;

/**
 * A scheduler in separate groups mode with a shared slot: teacher T is a member of groups A and B, and their slot holds
 * student A (group A) and student B (group B). The viewer V is in group A only and holds every scheduler capability
 * over other teachers' slots (manageallappointments, canseeotherteachersbooking, editall*) without
 * moodle/site:accessallgroups. T's slot is in V's scope through T's membership of A, but student B's appointment in it
 * is not: no door shows or changes it to V, as core's own rule in separate groups (by student membership) and the
 * export, overview and statistics of this activity already decide.
 *
 * Controls: student A's appointment in the same slot, T on their own slot, V once given accessallgroups, the editing
 * teacher (accessallgroups), and V's own slot holding student B.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(scheduler_permissions::class)]
#[CoversClass(rules::class)]
#[CoversFunction('scheduler_teacher_action')]
#[CoversFunction('scheduler_teacher_require_screen')]
#[CoversFunction('scheduler_can_read_file')]
final class student_scope_doors_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler in separate groups mode */
    private $scheduler;
    /** @var \stdClass group A */
    private $groupa;
    /** @var \stdClass group B */
    private $groupb;
    /** @var int id of the viewer's role */
    private $roleid;
    /** @var \stdClass non-editing teacher in groups A and B */
    private $teacher;
    /** @var \stdClass viewer in group A, with every scheduler capability and without accessallgroups */
    private $viewer;
    /** @var \stdClass editing teacher in no group, with accessallgroups */
    private $editor;
    /** @var \stdClass student in group A */
    private $studenta;
    /** @var \stdClass student in group B */
    private $studentb;

    /**
     * Create the course, groups, users and scheduler, and load the controller.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/renderable.php');
        require_once($CFG->dirroot . '/mod/scheduler/slotforms.php');
        require_once($CFG->dirroot . '/mod/scheduler/appointmentforms.php');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'teacher', ['firstname' => 'Tessa', 'lastname' => 'Shared']);
        $this->editor = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->studenta = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Alma', 'lastname' => 'Ingroup']);
        $this->studentb = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Bruno', 'lastname' => 'Outgroup']);

        $system = \context_system::instance()->id;
        $this->roleid = $gen->create_role(['shortname' => 'scopedviewer']);
        $caps = ['manage', 'attend', 'manageallappointments', 'canseeotherteachersbooking', 'editallgrades',
            'editallattended', 'editallnotes', 'viewslots'];
        foreach ($caps as $cap) {
            assign_capability('mod/scheduler:' . $cap, CAP_ALLOW, $this->roleid, $system);
        }
        accesslib_clear_all_caches_for_unit_testing();
        $this->viewer = $gen->create_and_enrol($this->course, 'scopedviewer', ['firstname' => 'Vera', 'lastname' => 'Viewer']);

        $this->groupa = $gen->create_group(['courseid' => $this->course->id]);
        $this->groupb = $gen->create_group(['courseid' => $this->course->id]);
        $memberships = [
            [$this->groupa, $this->teacher],
            [$this->groupb, $this->teacher],
            [$this->groupa, $this->studenta],
            [$this->groupa, $this->viewer],
            [$this->groupb, $this->studentb],
        ];
        foreach ($memberships as [$group, $user]) {
            $gen->create_group_member(['groupid' => $group->id, 'userid' => $user->id]);
        }

        $instance = $gen->create_module(
            'scheduler',
            ['course' => $this->course->id, 'usenotes' => 3, 'usebookingform' => 1, 'uploadmaxfiles' => 2, 'grade' => 10],
            ['groupmode' => SEPARATEGROUPS]
        );
        $this->scheduler = scheduler::load_by_id($instance->id);

        $context = $this->scheduler->get_context();
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $context, $this->viewer));
        $this->assertTrue(has_capability('moodle/site:accessallgroups', $context, $this->editor));
        $this->assertSame([(int) $this->groupa->id], $this->permissions($this->viewer)->get_group_restriction());

        $this->setUser($this->viewer);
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
     * Give the viewer moodle/site:accessallgroups in the activity.
     */
    private function grant_viewer_all_groups(): void {
        assign_capability('moodle/site:accessallgroups', CAP_ALLOW, $this->roleid, $this->scheduler->get_context()->id, true);
        accesslib_clear_all_caches_for_unit_testing();
    }

    /**
     * Create a future slot of a teacher with bookings.
     *
     * @param \stdClass $teacher
     * @param array $students users to book into it
     * @return slot
     */
    private function make_slot(\stdClass $teacher, array $students = []): slot {
        $slot = new slot($this->scheduler);
        $slot->teacherid = $teacher->id;
        $slot->starttime = time() + DAYSECS;
        $slot->duration = 15;
        $slot->exclusivity = 0;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $this->scheduler->visibility;
        foreach ($students as $student) {
            $app = $slot->create_appointment();
            $app->studentid = $student->id;
            $app->attended = 0;
            $app->appointmentnote = '<p>Note of ' . $student->firstname . '</p>';
            $app->appointmentnoteformat = FORMAT_HTML;
            $app->teachernote = '<p>Confidential of ' . $student->firstname . '</p>';
            $app->teachernoteformat = FORMAT_HTML;
        }
        $slot->save();
        return $this->scheduler->get_slot($slot->id);
    }

    /**
     * The appointment of a student in a slot.
     *
     * @param slot $slot
     * @param \stdClass $student
     * @return appointment
     */
    private static function app(slot $slot, \stdClass $student): appointment {
        foreach ($slot->get_appointments() as $app) {
            if ((int) $app->studentid === (int) $student->id) {
                return $app;
            }
        }
        throw new \coding_exception('No appointment of the student in the slot');
    }

    /**
     * The permissions of a user in the test scheduler.
     *
     * @param \stdClass $user
     * @return scheduler_permissions
     */
    private function permissions(\stdClass $user): scheduler_permissions {
        return new scheduler_permissions($this->scheduler->get_context(), $user->id);
    }

    /**
     * The rules of a user in the test scheduler.
     *
     * @param \stdClass $user
     * @return rules
     */
    private function rules(\stdClass $user): rules {
        return new rules($this->scheduler, $this->permissions($user), (int) $user->id);
    }

    /**
     * Every answer of the appointment predicates on one appointment.
     *
     * @param \stdClass $user
     * @param appointment $app
     * @return array function name => bool
     */
    private function answers(\stdClass $user, appointment $app): array {
        $permissions = $this->permissions($user);
        $rules = $this->rules($user);
        return [
            'appointment_in_scope' => $permissions->appointment_in_scope($app),
            'can_see_appointment' => $permissions->can_see_appointment($app),
            'can_edit_grade' => $permissions->can_edit_grade($app),
            'can_edit_attended' => $permissions->can_edit_attended($app),
            'can_edit_notes' => $permissions->can_edit_notes($app),
            'can_see_teacher_note' => $rules->can_see_teacher_note($app),
            'can_see_other_students' => $rules->can_see_other_students($app),
        ];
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
        $viewurl = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        \scheduler_teacher_action($action, $this->scheduler, $this->permissions($user), $viewurl);
    }

    /**
     * Assert that an action is refused with nopermissions.
     *
     * @param \stdClass $user
     * @param string $action
     * @param array $params
     */
    private function assert_refused(\stdClass $user, string $action, array $params = []): void {
        try {
            $this->act($user, $action, $params);
            $this->fail("Expected the refusal of {$action}");
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode, $action);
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
     * An appointment's stored field.
     *
     * @param appointment $app
     * @param string $field
     * @return mixed
     */
    private static function stored(appointment $app, string $field) {
        global $DB;
        return $DB->get_field('scheduler_appointment', $field, ['id' => $app->id]);
    }

    /**
     * The appointment predicates refuse the viewer student B's appointment in the shared slot and grant student A's;
     * the slot's teacher, the editing teacher and the viewer with accessallgroups are granted both.
     */
    public function test_predicates_follow_the_student_scope(): void {
        global $DB;
        $slot = $this->make_slot($this->teacher, [$this->studenta, $this->studentb]);
        $appa = self::app($slot, $this->studenta);
        $appb = self::app($slot, $this->studentb);
        $all = array_fill_keys(array_keys($this->answers($this->viewer, $appa)), true);
        $none = array_fill_keys(array_keys($all), false);

        $this->assertSame($none, $this->answers($this->viewer, $appb));
        $this->assertSame($all, $this->answers($this->viewer, $appa));
        // The slot itself stays visible to the viewer: its teacher is in group A.
        $this->assertTrue($this->permissions($this->viewer)->teacher_can_see_slot($slot));

        // Controls: the slot's teacher and the editing teacher see both students.
        $this->assertSame($all, $this->answers($this->teacher, $appb));
        $this->assertSame($all, $this->answers($this->editor, $appb));

        // The viewer's own slot keeps every booking, whatever the student's group.
        $own = $this->make_slot($this->viewer, [$this->studentb]);
        $this->assertSame($all, $this->answers($this->viewer, self::app($own, $this->studentb)));

        // A student of group A booked with a teacher of group B only: the slot is out of scope, so is the booking.
        $teacherb = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $this->getDataGenerator()->create_group_member(['groupid' => $this->groupb->id, 'userid' => $teacherb->id]);
        $outside = $this->make_slot($teacherb, [$this->studenta]);
        $this->assertSame($none, $this->answers($this->viewer, self::app($outside, $this->studenta)));
        $this->assertSame($all, $this->answers($this->editor, self::app($outside, $this->studenta)));

        // Not in separate groups mode, nothing bounds the viewer.
        $DB->set_field('course_modules', 'groupmode', VISIBLEGROUPS, ['id' => $this->scheduler->cmid]);
        $this->assertSame($all, $this->answers($this->viewer, $appb));
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->scheduler->cmid]);

        $this->grant_viewer_all_groups();
        $this->assertSame($all, $this->answers($this->viewer, $appb));
    }

    /**
     * The viewer's own booking, as a student, in a slot out of their scope: they see it through the student branch
     * and may not grade, mark or annotate it, though they hold editall* over the slots in their scope.
     */
    public function test_own_booking_out_of_scope_is_not_editable_by_its_student(): void {
        $teacherb = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $this->getDataGenerator()->create_group_member(['groupid' => $this->groupb->id, 'userid' => $teacherb->id]);
        assign_capability('mod/scheduler:appoint', CAP_ALLOW, $this->roleid, \context_system::instance()->id);
        accesslib_clear_all_caches_for_unit_testing();
        $slot = $this->make_slot($teacherb, [$this->viewer]);
        $answers = $this->answers($this->viewer, self::app($slot, $this->viewer));

        $this->assertTrue($answers['can_see_appointment']);
        $this->assertFalse($answers['appointment_in_scope']);
        $this->assertFalse($answers['can_edit_grade']);
        $this->assertFalse($answers['can_edit_attended']);
        $this->assertFalse($answers['can_edit_notes']);

        // Control: in a slot of the shared teacher the same booking is the viewer's to edit.
        $shared = $this->make_slot($this->teacher, [$this->viewer]);
        $this->assertTrue($this->permissions($this->viewer)->can_edit_grade(self::app($shared, $this->viewer)));
    }

    /**
     * The grouping of the activity bounds the groups: a group of student B's outside the grouping does not bring
     * them into the viewer's scope.
     */
    public function test_student_scope_respects_the_grouping(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->groupb->id]);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->scheduler->cmid]);
        // The viewer and student B now share group A, which is outside the grouping.
        $gen->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->studentb->id]);
        $slot = $this->make_slot($this->teacher, [$this->studentb]);

        $this->assertSame([], $this->permissions($this->viewer)->get_group_restriction());
        $this->assertFalse($this->permissions($this->viewer)->appointment_in_scope(self::app($slot, $this->studentb)));

        // Control: the viewer joins group B, in the grouping.
        $gen->create_group_member(['groupid' => $this->groupb->id, 'userid' => $this->viewer->id]);
        $this->assertTrue($this->permissions($this->viewer)->appointment_in_scope(self::app($slot, $this->studentb)));
    }

    /**
     * The student screens list the co-booked students of a slot within the student's groups: student A sees their
     * own booking and not student B's; nothing bounds them in visible groups mode.
     */
    public function test_co_booked_students_follow_the_student_scope(): void {
        global $DB;
        $slot = $this->make_slot($this->teacher, [$this->studenta, $this->studentb]);
        $ids = fn(\stdClass $user) => array_map(
            fn(appointment $app) => (int) $app->studentid,
            $this->rules($user)->co_booked_appointments($slot)
        );

        $this->assertFalse($this->permissions($this->studenta)->student_visible((int) $this->studentb->id));
        $this->assertSame([(int) $this->studenta->id], $ids($this->studenta));
        $this->assertSame([(int) $this->studentb->id], $ids($this->studentb));

        // Control: in visible groups mode every co-booked student is listed.
        $DB->set_field('course_modules', 'groupmode', VISIBLEGROUPS, ['id' => $this->scheduler->cmid]);
        $this->assertSame([(int) $this->studenta->id, (int) $this->studentb->id], $ids($this->studenta));
    }

    /**
     * Every co-booked list of the student screens goes through rules::co_booked_appointments(); none walks a slot's
     * appointments itself.
     */
    public function test_student_screens_list_only_co_booked_appointments(): void {
        global $CFG;
        $studentview = file_get_contents($CFG->dirroot . '/mod/scheduler/studentview.php');
        $this->assertSame(3, substr_count($studentview, '->co_booked_appointments('));
        $this->assertSame(0, substr_count($studentview, '->get_appointments()'));
        $viewstudent = file_get_contents($CFG->dirroot . '/mod/scheduler/viewstudent.php');
        $this->assertSame(1, substr_count($viewstudent, '->co_booked_appointments('));
        $this->assertSame(0, substr_count($viewstudent, '->get_appointments()'));
    }

    /**
     * A student booked with a teacher outside their groups keeps the other-students tab of their own booking;
     * another student's booking in that slot stays out of reach.
     */
    public function test_own_booking_keeps_its_other_students_tab(): void {
        global $DB;
        $teacherb = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $this->getDataGenerator()->create_group_member(['groupid' => $this->groupb->id, 'userid' => $teacherb->id]);
        $slot = $this->make_slot($teacherb, [$this->studenta, $this->studentb]);
        $DB->set_field('scheduler_slots', 'visibility', SCHEDULER_VISIBILITY_ALL, ['id' => $slot->id]);
        $slot = $this->scheduler->get_slot($slot->id);

        $this->assertTrue($this->rules($this->studenta)->can_see_other_students(self::app($slot, $this->studenta)));
        $this->assertFalse($this->rules($this->studenta)->can_see_other_students(self::app($slot, $this->studentb)));
    }

    /**
     * The other-students tab of viewstudent.php and the slot list of teacherview.php list the appointments of
     * rules::visible_slot_appointments(): student A's only for the viewer, both for the slot's teacher and the
     * editing teacher.
     */
    public function test_visible_slot_appointments_follow_the_student_scope(): void {
        $slot = $this->make_slot($this->teacher, [$this->studenta, $this->studentb]);
        $ids = fn(\stdClass $user) => array_map(
            fn(appointment $app) => (int) $app->studentid,
            $this->rules($user)->visible_slot_appointments($slot)
        );

        $this->assertSame([(int) $this->studenta->id], $ids($this->viewer));
        $both = [(int) $this->studenta->id, (int) $this->studentb->id];
        $this->assertEqualsCanonicalizing($both, $ids($this->teacher));
        $this->assertEqualsCanonicalizing($both, $ids($this->editor));
    }

    /**
     * viewstudent.php cannot be included by a test (it ends in exit): its teacher table of the other students in the
     * slot iterates the visible appointments, not the slot's whole list.
     */
    public function test_viewstudent_other_students_table_lists_the_visible_appointments(): void {
        global $CFG;
        $source = file_get_contents($CFG->dirroot . '/mod/scheduler/viewstudent.php');
        $this->assertSame(1, preg_match('~if \(\$rules->can_see_teacher_note\(\$appointment\)\) \{(.*?)\} else \{~s', $source, $m));
        $this->assertStringContainsString('foreach ($rules->visible_slot_appointments($slot) as $otherappointment)', $m[1]);
        $this->assertStringNotContainsString('get_appointments()', $m[1]);
    }

    /**
     * The slot list of the teacher view, rendered as the viewer, names student A and not student B.
     */
    #[RunInSeparateProcess]
    public function test_teacher_slot_list_hides_another_groups_student(): void {
        $this->make_slot($this->teacher, [$this->studenta, $this->studentb]);
        $html = $this->render_teacherview($this->viewer);
        $this->assertStringContainsString(fullname($this->studenta), $html);
        $this->assertStringNotContainsString(fullname($this->studentb), $html);
    }

    /**
     * Control of the slot list (a separate process: teacherview.php declares a function): the viewer with
     * accessallgroups is shown student B.
     */
    #[RunInSeparateProcess]
    public function test_teacher_slot_list_shows_every_student_with_all_groups(): void {
        $this->make_slot($this->teacher, [$this->studenta, $this->studentb]);
        $this->grant_viewer_all_groups();
        $html = $this->render_teacherview($this->viewer);
        $this->assertStringContainsString(fullname($this->studenta), $html);
        $this->assertStringContainsString(fullname($this->studentb), $html);
    }

    /**
     * The teacher view's slot list as a user sees it, the way view.php includes it.
     *
     * @param \stdClass $user
     * @return string
     */
    private function render_teacherview(\stdClass $user): string {
        global $CFG, $DB, $PAGE, $USER, $COURSE, $SESSION;
        $this->setUser($user);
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
        $action = 'view';
        $subaction = '';
        $offset = 0;
        $subpage = 'allappointments';
        ob_start();
        include($CFG->dirroot . '/mod/scheduler/teacherview.php');
        return ob_get_clean();
    }

    /**
     * The files of student B's appointment are not served to the viewer, through the pluginfile callback and the
     * file browser; those of student A's in the same slot are, and the editing teacher is served both.
     */
    public function test_files_of_another_groups_student_are_not_served(): void {
        $slot = $this->make_slot($this->teacher, [$this->studenta, $this->studentb]);
        $context = $this->scheduler->get_context();
        $cm = get_fast_modinfo($this->course)->get_cm($this->scheduler->cmid);
        $areas = ['appointmentnote', 'teachernote', 'studentfiles'];
        $items = [];
        foreach (['a' => $this->studenta, 'b' => $this->studentb] as $key => $student) {
            $items[$key] = (int) self::app($slot, $student)->id;
            foreach ($areas as $area) {
                get_file_storage()->create_file_from_string([
                    'contextid' => $context->id, 'component' => 'mod_scheduler', 'filearea' => $area,
                    'itemid' => $items[$key], 'filepath' => '/', 'filename' => 'f.txt',
                ], 'x');
            }
        }

        // Creating the slots set up the page for output; the callback sets the course of a fresh page.
        $resolve = function (\stdClass $user, string $area, int $itemid) use ($cm, $context): ?\stored_file {
            $GLOBALS['PAGE'] = new \moodle_page();
            $this->setUser($user);
            return scheduler_pluginfile_resolve($this->course, $cm, $context, $area, [$itemid, 'f.txt']);
        };
        foreach ($areas as $area) {
            $this->assertNull($resolve($this->viewer, $area, $items['b']), $area);
            $this->assertNull(
                get_file_browser()->get_file_info($context, 'mod_scheduler', $area, $items['b'], '/', 'f.txt'),
                $area
            );
            $this->assertFalse(scheduler_can_read_file($this->scheduler, $area, $items['b'], (int) $this->viewer->id), $area);
            // Controls: student A's file in the same slot, and the editing teacher on student B's.
            $this->assertNotNull($resolve($this->viewer, $area, $items['a']), $area);
            $this->assertNotNull($resolve($this->editor, $area, $items['b']), $area);
        }
    }

    /**
     * saveseen on the shared slot writes student A's flag and leaves student B's as stored; the slot's teacher writes
     * both.
     */
    public function test_saveseen_skips_another_groups_student(): void {
        global $DB;
        $slot = $this->make_slot($this->teacher, [$this->studenta, $this->studentb]);
        $appa = self::app($slot, $this->studenta);
        $appb = self::app($slot, $this->studentb);
        $DB->set_field('scheduler_appointment', 'attended', 1, ['id' => $appb->id]);

        $this->assert_accepted($this->viewer, 'saveseen', ['slotid' => $slot->id, 'seen' => [$appa->id]]);
        $this->assertSame(1, (int) self::stored($appa, 'attended'));
        $this->assertSame(1, (int) self::stored($appb, 'attended'));

        // Control: the slot's teacher unticks student B.
        $this->assert_accepted($this->teacher, 'saveseen', ['slotid' => $slot->id, 'seen' => [$appa->id]]);
        $this->assertSame(0, (int) self::stored($appb, 'attended'));
    }

    /**
     * "Distribute to the whole slot" copies student A's grade to no appointment out of the viewer's scope, and does
     * not rewrite student B's row at all; the slot's teacher copies it to student B.
     */
    public function test_distribute_skips_another_groups_student(): void {
        global $DB;
        $slot = $this->make_slot($this->teacher, [$this->studenta, $this->studentb]);
        $appa = self::app($slot, $this->studenta);
        $appb = self::app($slot, $this->studentb);
        $appa->grade = 7;
        $appa->save();
        // Written after the slot was loaded: a save of the loaded student B would put the old value back.
        $DB->set_field('scheduler_appointment', 'attended', 1, ['id' => $appb->id]);

        $this->setUser($this->viewer);
        $this->rules($this->viewer)->distribute_appointment_data($appa);
        $this->assertNull(self::stored($appb, 'grade'));
        $this->assertSame(1, (int) self::stored($appb, 'attended'));

        // Control: the slot's teacher distributes to student B.
        $slot = $this->scheduler->get_slot($slot->id);
        $this->setUser($this->teacher);
        $this->rules($this->teacher)->distribute_appointment_data(self::app($slot, $this->studenta));
        $this->assertSame(7, (int) self::stored($appb, 'grade'));
    }

    /**
     * The slot-level writes refuse the viewer the shared slot, which holds student B, and change nothing; the same
     * writes are accepted on a slot of the same teacher holding student A only, on the viewer's own slot holding
     * student B, and for the editing teacher.
     */
    public function test_slot_writes_refuse_a_slot_with_another_groups_student(): void {
        global $DB;
        $shared = $this->make_slot($this->teacher, [$this->studenta, $this->studentb]);
        $ina = $this->make_slot($this->teacher, [$this->studenta]);
        $own = $this->make_slot($this->viewer, [$this->studentb]);

        $this->assertFalse($this->permissions($this->viewer)->can_edit_slot($shared));
        $this->assertTrue($this->permissions($this->viewer)->can_edit_slot($ina));
        $this->assertTrue($this->permissions($this->viewer)->can_edit_slot($own));
        $this->assertTrue($this->permissions($this->teacher)->can_edit_slot($shared));

        $screen = function (slot $slot): \stdClass {
            $this->setUser($this->viewer);
            $_GET = ['slotid' => $slot->id];
            $_POST = [];
            $permissions = $this->permissions($this->viewer);
            $rules = new rules($this->scheduler, $permissions, (int) $this->viewer->id);
            return \scheduler_teacher_require_screen('updateslot', '', $this->scheduler, $permissions, $rules);
        };
        try {
            $screen($shared);
            $this->fail('Expected the refusal of the updateslot screen');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertSame((int) $ina->id, (int) $screen($ina)->slot->id);
        $this->assertSame((int) $own->id, (int) $screen($own)->slot->id);

        $this->assert_refused($this->viewer, 'revokeall', ['slotid' => $shared->id]);
        $this->assertSame(2, $DB->count_records('scheduler_appointment', ['slotid' => $shared->id]));
        $this->assert_refused($this->viewer, 'allowgroup', ['slotid' => $shared->id]);
        $this->assert_refused($this->viewer, 'deleteslot', ['slotid' => $shared->id]);
        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $shared->id]));

        $this->assert_accepted($this->viewer, 'deleteslot', ['slotid' => $ina->id]);
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $ina->id]));
        $this->assert_accepted($this->viewer, 'revokeall', ['slotid' => $own->id]);
        $this->assertSame(0, $DB->count_records('scheduler_appointment', ['slotid' => $own->id]));

        // Control: the editing teacher deletes the shared slot.
        $this->assert_accepted($this->editor, 'deleteslot', ['slotid' => $shared->id]);
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $shared->id]));
    }

    /**
     * deleteall keeps the shared slot, which holds a booking out of the viewer's scope, and deletes the slot of the
     * same teacher that holds student A only.
     */
    public function test_delete_all_keeps_a_slot_with_another_groups_student(): void {
        global $DB;
        $shared = $this->make_slot($this->teacher, [$this->studenta, $this->studentb]);
        $ina = $this->make_slot($this->teacher, [$this->studenta]);

        \core\notification::fetch();
        $this->assert_accepted($this->viewer, 'deleteall');
        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $shared->id]));
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $ina->id]));
        // The slot out of scope is not told about: no "kept" beside the count of slots deleted.
        $this->assertCount(1, \core\notification::fetch());

        $this->grant_viewer_all_groups();
        $this->assert_accepted($this->viewer, 'deleteall');
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $shared->id]));
    }

    /**
     * Count the files in a user's draft areas.
     *
     * @param \stdClass $user
     * @return int
     */
    private static function draft_files(\stdClass $user): int {
        $usercontext = \context_user::instance($user->id);
        return count(get_file_storage()->get_area_files($usercontext->id, 'user', 'draft', false, 'id', false));
    }

    /**
     * Prepare the appointment form of an appointment as a user, the way viewstudent.php does.
     *
     * @param \stdClass $user
     * @param appointment $app
     */
    private function prepare_appointment_form(\stdClass $user, appointment $app): void {
        global $PAGE, $output;
        $this->setUser($user);
        $PAGE = new \moodle_page();
        $GLOBALS['PAGE'] = $PAGE;
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $PAGE->set_context($this->scheduler->get_context());
        $output = $PAGE->get_renderer('mod_scheduler');
        $permissions = $this->permissions($user);
        $form = new \scheduler_editappointment_form($app, new \moodle_url('/mod/scheduler/view.php'), $permissions, false);
        $form->set_data($form->prepare_appointment_data($app));
    }

    /**
     * N1: the appointment form copies the note files into a draft area only for a viewer who may edit the notes; a
     * viewer who may only see the appointment gets no draft copy of the confidential files.
     */
    public function test_appointment_form_prepares_no_draft_for_a_reader(): void {
        $slot = $this->make_slot($this->teacher, [$this->studenta]);
        $app = self::app($slot, $this->studenta);
        $context = $this->scheduler->get_context();
        foreach (['appointmentnote', 'teachernote'] as $area) {
            get_file_storage()->create_file_from_string([
                'contextid' => $context->id, 'component' => 'mod_scheduler', 'filearea' => $area,
                'itemid' => $app->id, 'filepath' => '/', 'filename' => $area . '.txt',
            ], 'secret');
        }

        $reader = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $teacherrole = (int) \core\di::get(\moodle_database::class)->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_ALLOW, $teacherrole, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->getDataGenerator()->create_group_member(['groupid' => $this->groupa->id, 'userid' => $reader->id]);
        $this->assertTrue($this->permissions($reader)->can_see_appointment($app));
        $this->assertFalse($this->permissions($reader)->can_edit_notes($app));

        $this->prepare_appointment_form($reader, $app);
        $this->assertSame(0, self::draft_files($reader));

        // Control: the viewer may edit the notes and gets both files in a draft area.
        $before = self::draft_files($this->viewer);
        $this->prepare_appointment_form($this->viewer, $app);
        $this->assertSame($before + 2, self::draft_files($this->viewer));
    }

    /**
     * N1: the slot form reads the draft item id each repeated note editor posts, and prepares a note editor only
     * when the activity uses that note.
     */
    public function test_slot_form_reads_the_posted_note_draft_ids(): void {
        global $DB, $PAGE, $output;
        $slot = $this->make_slot($this->teacher, [$this->studenta]);
        $this->setUser($this->teacher);
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $PAGE->set_context($this->scheduler->get_context());
        $output = $PAGE->get_renderer('mod_scheduler');
        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);

        $_POST = [
            'sesskey' => sesskey(),
            '_qf__scheduler_editslot_form' => 1,
            'appointmentnote_editor' => [0 => ['itemid' => 4242, 'text' => '', 'format' => FORMAT_HTML]],
            'teachernote_editor' => [0 => ['itemid' => 4343, 'text' => '', 'format' => FORMAT_HTML]],
        ];
        $form = new \scheduler_editslot_form($url, $this->scheduler, $this->scheduler->get_cm(), '', ['slotid' => $slot->id]);
        $data = $form->prepare_formdata($slot);
        $this->assertSame(4242, (int) $data->appointmentnote_editor[0]['itemid']);
        $this->assertSame(4343, (int) $data->teachernote_editor[0]['itemid']);

        // Control: nothing posted, a fresh draft area per editor.
        $_POST = [];
        $form = new \scheduler_editslot_form($url, $this->scheduler, $this->scheduler->get_cm(), '', ['slotid' => $slot->id]);
        $data = $form->prepare_formdata($slot);
        $this->assertNotEquals(4242, (int) $data->appointmentnote_editor[0]['itemid']);
        $this->assertGreaterThan(0, (int) $data->appointmentnote_editor[0]['itemid']);

        // An activity that uses no notes prepares no note editor and copies no file.
        $DB->set_field('scheduler', 'usenotes', 0, ['id' => $this->scheduler->id]);
        $scheduler = scheduler::load_by_id($this->scheduler->id);
        $slot = $scheduler->get_slot($slot->id);
        $before = self::draft_files($this->teacher);
        get_file_storage()->create_file_from_string([
            'contextid' => $scheduler->get_context()->id, 'component' => 'mod_scheduler', 'filearea' => 'teachernote',
            'itemid' => self::app($slot, $this->studenta)->id, 'filepath' => '/', 'filename' => 'f.txt',
        ], 'secret');
        $form = new \scheduler_editslot_form($url, $scheduler, $scheduler->get_cm(), '', ['slotid' => $slot->id]);
        $data = $form->prepare_formdata($slot);
        $this->assertObjectNotHasProperty('appointmentnote_editor', $data);
        $this->assertObjectNotHasProperty('teachernote_editor', $data);
        $this->assertSame($before, self::draft_files($this->teacher));
    }
}
