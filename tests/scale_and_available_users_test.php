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
 * Tests of the scale levels a grade is printed with, and of the available users of a list of groups.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversClass;
use mod_scheduler\model\scheduler;

/**
 * Scale levels reach HTML formatted; the available users of a list of groups hold the capability asked for, and an
 * empty list of groups is nobody.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_scheduler_renderer::class)]
#[CoversClass(scheduler::class)]
final class scale_and_available_users_test extends \advanced_testcase {
    /**
     * A scale level carrying markup is printed escaped in the grade and in the grade choices; the export writes it
     * back as plain text.
     */
    public function test_scale_levels_are_formatted(): void {
        global $CFG, $PAGE;
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/exportlib.php');

        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $scale = $gen->create_scale(['courseid' => $course->id, 'scale' => 'Poor,<b onmouseover="x()">Fair</b> & good']);
        $instance = $gen->create_module('scheduler', ['course' => $course->id, 'grade' => -$scale->id]);
        $scheduler = scheduler::load_by_id($instance->id);
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]);
        $output = $PAGE->get_renderer('mod_scheduler');

        $levels = $output->get_scale_levels($scale->id);
        $this->assertSame('Poor', $levels[1]);
        $this->assertStringNotContainsString('<b', $levels[2]);
        $this->assertStringNotContainsString('onmouseover', $levels[2]);
        $this->assertStringContainsString('&amp;', $levels[2]);
        $this->assertStringNotContainsString('<b', $output->format_grade($scheduler, 2));
        $this->assertStringNotContainsString('<b', implode('', $output->grading_choices($scheduler)));

        // The export writes a cell as text: the grade comes back decoded, without the markup.
        $field = new \scheduler_grade_field();
        $field->set_renderer($output);
        $slot = new model\slot($scheduler);
        $app = $slot->create_appointment();
        $app->studentid = $gen->create_and_enrol($course, 'student')->id;
        $app->grade = 2;
        $this->assertSame('Fair & good', $field->get_value($slot, $app));
    }

    /**
     * The available teachers of a list of groups are the members holding attend, not the students; the available
     * students of the same list are the students; an empty list returns nobody without a warning.
     */
    public function test_available_users_of_a_group_list(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'teacher');
        $student = $gen->create_and_enrol($course, 'student');
        $group = $gen->create_group(['courseid' => $course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $teacher->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
        $instance = $gen->create_module('scheduler', ['course' => $course->id]);
        $scheduler = scheduler::load_by_id($instance->id);

        $ids = fn(array $users) => array_map('intval', array_keys($users));
        $this->assertSame([(int) $teacher->id], $ids($scheduler->get_available_teachers([$group->id])));
        $this->assertSame([(int) $student->id], $ids($scheduler->get_available_students([$group->id])));
        $this->assertSame([(int) $teacher->id], $ids($scheduler->get_available_teachers([$group->id => $group])));

        // The empty list must not even read element 0: turn the warning into an exception, whatever failOnWarning does.
        set_error_handler(function (int $no, string $str, string $file, int $line): bool {
            throw new \ErrorException($str, 0, $no, $file, $line);
        });
        try {
            $this->assertSame([], $scheduler->get_available_students([]));
            $this->assertSame([], $scheduler->get_available_teachers([]));
        } finally {
            restore_error_handler();
        }
        $this->assertSame(0, $scheduler->get_students_for_scheduling([]));
        // Control: no group filter at all lists the student.
        $this->assertArrayHasKey($student->id, $scheduler->get_available_students(0));
    }
}
