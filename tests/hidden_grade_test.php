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
 * Tests that a grade the gradebook hides from a student is shown to them on no path.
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
 * A scheduler graded out of 100; the student's attended appointment in a past slot of the teacher is graded 80. Each
 * path is read while the scheduler's grade item is hidden (no grade for the student, the teacher still sees it) and
 * after it is shown again (the control: the student sees it).
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(scheduler::class)]
#[CoversClass(\scheduler_appointment_info::class)]
#[CoversClass(\scheduler_editappointment_form::class)]
#[CoversFunction('scheduler_user_complete')]
#[CoversFunction('scheduler_user_outline')]
final class hidden_grade_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler graded out of 100 */
    private $scheduler;
    /** @var \stdClass non-editing teacher */
    private $teacher;
    /** @var \stdClass student */
    private $student;
    /** @var slot past slot of the teacher, attended by the student */
    private $slot;

    /** The appointment grade as format_grade() prints it. */
    private const GRADE = '80/100';

    /** The gradebook grade as the outline prints it. */
    private const GBGRADE = '80.00 / 100.00';

    /**
     * Create the course, users, scheduler and graded appointment.
     */
    protected function setUp(): void {
        global $CFG, $PAGE, $output;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/renderable.php');
        require_once($CFG->dirroot . '/mod/scheduler/appointmentforms.php');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'teacher');
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $instance = $gen->create_module(
            'scheduler',
            ['course' => $this->course->id, 'grade' => 100, 'bookinginstructions' => '']
        );
        $this->scheduler = scheduler::load_by_id($instance->id);

        $slot = new slot($this->scheduler);
        $slot->teacherid = $this->teacher->id;
        $slot->starttime = time() - DAYSECS;
        $slot->duration = 15;
        $slot->exclusivity = 1;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $this->scheduler->visibility;
        $app = $slot->create_appointment();
        $app->studentid = $this->student->id;
        $app->attended = 1;
        $app->grade = 80;
        $slot->save();
        $this->slot = $this->scheduler->get_slot($slot->id);

        $context = $this->scheduler->get_context();
        $this->assertFalse(has_capability('moodle/grade:viewhidden', $context, $this->student));
        $this->assertTrue(has_capability('moodle/grade:viewhidden', $context, $this->teacher));
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $PAGE->set_context($context);
        // The appointment form reads the module's renderer from this global, as viewstudent.php leaves it.
        $output = $PAGE->get_renderer('mod_scheduler');
    }

    /**
     * Hide or show the scheduler's grade item in the gradebook.
     *
     * @param bool $hidden
     */
    private function set_item_hidden(bool $hidden): void {
        $item = \grade_item::fetch([
            'itemtype' => 'mod',
            'itemmodule' => 'scheduler',
            'iteminstance' => $this->scheduler->id,
            'courseid' => $this->course->id,
        ]);
        $this->assertNotFalse($item);
        $item->set_hidden($hidden ? 1 : 0, true);
    }

    /**
     * The student's appointment.
     *
     * @return model\appointment
     */
    private function appointment(): model\appointment {
        return $this->slot->get_student_appointment($this->student->id);
    }

    /**
     * The student screen as the student sees it (view.php includes studentview.php with these variables).
     *
     * @return string the HTML of the page
     */
    private function studentview(): string {
        global $CFG, $DB, $OUTPUT, $PAGE, $USER;
        $this->setUser($this->student);
        $scheduler = scheduler::load_by_id($this->scheduler->id);
        $cm = $scheduler->get_cm();
        $course = $DB->get_record('course', ['id' => $cm->course]);
        $context = $scheduler->get_context();
        $permissions = new scheduler_permissions($context, $USER->id);
        $output = $PAGE->get_renderer('mod_scheduler');
        $action = 'view';
        $subaction = '';
        $offset = -1;
        ob_start();
        include($CFG->dirroot . '/mod/scheduler/studentview.php');
        return ob_get_clean();
    }

    /**
     * The predicate: no grades without grading; a hidden grade only to a viewer holding moodle/grade:viewhidden.
     */
    public function test_can_view_grade_of(): void {
        $studentid = (int) $this->student->id;
        $this->assertTrue($this->scheduler->can_view_grade_of($studentid, $studentid));

        $this->set_item_hidden(true);
        $this->assertTrue($this->scheduler->get_gradebook_info($studentid)->hidden);
        $this->assertFalse($this->scheduler->can_view_grade_of($studentid, $studentid));
        $this->assertTrue($this->scheduler->can_view_grade_of($studentid, (int) $this->teacher->id));

        $this->set_item_hidden(false);
        $this->assertTrue($this->scheduler->can_view_grade_of($studentid, $studentid));

        $this->scheduler->scale = 0;
        $this->assertFalse($this->scheduler->can_view_grade_of($studentid, (int) $this->teacher->id));
    }

    /**
     * Another viewer without moodle/grade:viewhidden (here a student of the course; on report/outline a parent role) is
     * refused a hidden grade, as core's outline reports refuse it; a teacher holding the capability keeps it.
     */
    public function test_a_third_party_without_viewhidden_is_refused_a_hidden_grade(): void {
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $studentid = (int) $this->student->id;
        $this->assertFalse(has_capability('moodle/grade:viewhidden', $this->scheduler->get_context(), $other));

        // Control: the grade is shown to the other viewer while the gradebook shows it.
        $this->assertTrue($this->scheduler->can_view_grade_of($studentid, (int) $other->id));

        $this->set_item_hidden(true);
        $this->assertFalse($this->scheduler->can_view_grade_of($studentid, (int) $other->id));
        $this->assertTrue($this->scheduler->can_view_grade_of($studentid, (int) $this->teacher->id));
    }

    /**
     * The viewhidden exception is the plugin's lapse-aware read: a student who also holds a teacher role whose
     * enrolment is suspended is refused the hidden grade (the role outlives the enrolment); the same user with an
     * active enrolment keeps it.
     */
    public function test_viewhidden_of_a_lapsed_role_does_not_show_a_hidden_grade(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $user = $gen->create_and_enrol($this->course, 'student');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        role_assign($roleid, $user->id, \context_course::instance($this->course->id)->id);
        $context = $this->scheduler->get_context();
        $this->set_item_hidden(true);
        $userid = (int) $user->id;

        // Control: the active teacher role sees the hidden grade.
        $this->assertTrue(has_capability('moodle/grade:viewhidden', $context, $user));
        $this->assertTrue($this->scheduler->can_view_grade_of($userid, $userid));

        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($instance, $userid, ENROL_USER_SUSPENDED);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertTrue(has_capability('moodle/grade:viewhidden', $context, $user), 'the role outlives the enrolment');
        $this->assertFalse($this->scheduler->can_view_grade_of($userid, $userid));
    }

    /**
     * The student screen prints neither the appointment grade nor the total grade while the item is hidden, and both
     * once it is shown.
     */
    public function test_student_screen(): void {
        $this->set_item_hidden(true);
        $html = $this->studentview();
        $this->assertStringNotContainsString(self::GRADE, $html);
        $this->assertStringNotContainsString('class="totalgrade"', $html);

        $this->set_item_hidden(false);
        $html = $this->studentview();
        $this->assertStringContainsString(self::GRADE, $html);
        $this->assertStringContainsString('class="totalgrade"', $html);
    }

    /**
     * The booking details (studentview.controller.php, what=viewbooking) print no grade row while the item is
     * hidden; the row is back once it is shown.
     */
    public function test_booking_details(): void {
        global $PAGE;
        $this->setUser($this->student);
        $output = $PAGE->get_renderer('mod_scheduler');

        $this->set_item_hidden(true);
        $info = \scheduler_appointment_info::make_from_appointment($this->slot, $this->appointment());
        $this->assertFalse($info->showgrade);
        $this->assertStringNotContainsString(self::GRADE, $output->render($info));

        $this->set_item_hidden(false);
        $info = \scheduler_appointment_info::make_from_appointment($this->slot, $this->appointment());
        $this->assertStringContainsString(self::GRADE, $output->render($info));
    }

    /**
     * The appointment screen of viewstudent.php shows a student reaching it for their own appointment no grade while
     * the item is hidden; the teacher, who edits the grade, and the student after the item is shown, see it.
     */
    public function test_appointment_form(): void {
        $render = function (\stdClass $user): string {
            $this->setUser($user);
            $permissions = new scheduler_permissions($this->scheduler->get_context(), $user->id);
            $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
            return (new \scheduler_editappointment_form($this->appointment(), $url, $permissions, false))->render();
        };

        $this->set_item_hidden(true);
        $this->assertStringNotContainsString(self::GRADE, $render($this->student));
        $this->assertStringContainsString('name="grade"', $render($this->teacher));

        $this->set_item_hidden(false);
        $this->assertStringContainsString(self::GRADE, $render($this->student));
    }

    /**
     * The user complete and outline reports, viewed by the student, carry no grade while the item is hidden; viewed
     * by the teacher they do; the student sees them once the item is shown.
     */
    public function test_user_reports(): void {
        $cm = get_fast_modinfo($this->course)->get_cm($this->scheduler->cmid);
        $instance = $this->scheduler->get_data();
        $complete = function (\stdClass $viewer) use ($cm, $instance): string {
            $this->setUser($viewer);
            ob_start();
            scheduler_user_complete($this->course, $this->student, $cm, $instance);
            return ob_get_clean();
        };
        $outline = function (\stdClass $viewer) use ($cm, $instance): string {
            $this->setUser($viewer);
            return (string) scheduler_user_outline($this->course, $this->student, $cm, $instance)->info;
        };

        $this->set_item_hidden(true);
        $this->assertStringNotContainsString(self::GRADE, $complete($this->student));
        $this->assertStringNotContainsString(get_string('gradeingradebook', 'scheduler'), $complete($this->student));
        $this->assertStringNotContainsString(self::GBGRADE, $outline($this->student));
        $this->assertStringContainsString(self::GRADE, $complete($this->teacher));
        $this->assertStringContainsString(get_string('gradeingradebook', 'scheduler'), $complete($this->teacher));
        $this->assertStringContainsString(self::GBGRADE, $outline($this->teacher));

        $this->set_item_hidden(false);
        $this->assertStringContainsString(self::GRADE, $complete($this->student));
        $this->assertStringContainsString(self::GBGRADE, $outline($this->student));
    }
}
