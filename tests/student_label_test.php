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

namespace mod_scheduler;

use mod_scheduler\local\teacher\student_label;
use mod_scheduler\model\scheduler;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The slot form's student label names only students of the form.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(student_label::class)]
final class student_label_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var \stdClass teacher */
    private $teacher;
    /** @var \stdClass student booked in the slot */
    private $booked;
    /** @var scheduler the activity */
    private $scheduler;
    /** @var int the slot */
    private $slotid;

    /**
     * An activity with one slot booked by one student.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->booked = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Booked']);
        $instance = $gen->create_module('scheduler', ['course' => $this->course->id], [
            'slottimes' => [time() + DAYSECS],
            'slotteachers' => [$this->teacher->id],
            'slotstudents' => [[$this->booked->id]],
        ]);
        $this->scheduler = scheduler::load_by_id($instance->id);
        $this->slotid = (int) $DB->get_field('scheduler_slots', 'id', ['schedulerid' => $instance->id]);
        $this->setUser($this->teacher);
    }

    /**
     * An account outside the course gets no label; a student the teacher may schedule gets one.
     */
    public function test_an_account_outside_the_course_gets_no_label(): void {
        $gen = $this->getDataGenerator();
        $outsider = $gen->create_user(['firstname' => 'Outsider']);
        $student = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Schedulable']);
        $label = new student_label((int) $this->scheduler->id, 0);

        $this->assertFalse($label($outsider->id));
        $this->assertFalse($label(get_admin()->id));
        $this->assertFalse($label(0));
        $this->assertStringContainsString('Schedulable', $label($student->id));
    }

    /**
     * A student booked in the edited slot keeps the label after leaving the course; in another slot's form they
     * get none.
     */
    public function test_a_booked_student_keeps_the_label_only_in_their_slot(): void {
        global $DB;
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($instance, $this->booked->id);

        $inslot = new student_label((int) $this->scheduler->id, $this->slotid);
        $this->assertStringContainsString('Booked', $inslot($this->booked->id));
        $this->assertFalse((new student_label((int) $this->scheduler->id, 0))($this->booked->id));

        // Another account gets no label in the booked slot's form either.
        $outsider = $this->getDataGenerator()->create_user();
        $this->assertFalse((new student_label((int) $this->scheduler->id, $this->slotid))($outsider->id));
    }

    /**
     * The label survives formslib's clone of repeated elements.
     */
    public function test_the_label_survives_a_full_clone(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Cloned']);
        $label = fullclone(new student_label((int) $this->scheduler->id, 0));
        $this->assertStringContainsString('Cloned', $label($student->id));
    }

    /**
     * The slot form's autocomplete takes its labels from this class, not from a function that answers for any id.
     */
    public function test_the_slot_form_uses_the_scoped_label(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/scheduler/lib.php');
        $source = file_get_contents($CFG->dirroot . '/mod/scheduler/slotforms.php');
        $this->assertStringContainsString('$label = new \\mod_scheduler\\local\\teacher\\student_label(', $source);
        $this->assertStringContainsString('\'valuehtmlcallback\' => $label,', $source);
        $this->assertFalse(function_exists('scheduler_student_autocomplete_callback'));
    }
}
