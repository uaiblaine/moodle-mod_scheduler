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
 * Tests of the mod_scheduler_studentid web service, entered through the external API.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use core_external\external_api;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Who may search a scheduler's students, and which students they get.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(external::class)]
#[CoversClass(local\teacher\rules::class)]
final class external_studentid_test extends \advanced_testcase {
    /** @var \stdClass The course of the scheduler. */
    private \stdClass $course;

    /** @var \stdClass The scheduler activity record (with cmid). */
    private \stdClass $scheduler;

    /** @var \stdClass A student of the course, in group A. */
    private \stdClass $studenta;

    /** @var \stdClass A student of the course, in group B. */
    private \stdClass $studentb;

    /** @var \stdClass A non-editing teacher of the course, in group A. */
    private \stdClass $teacher;

    /** @var \stdClass Group A. */
    private \stdClass $groupa;

    /** @var \stdClass Group B. */
    private \stdClass $groupb;

    /**
     * One course, two groups, a scheduler, two students and a non-editing teacher.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $dg = $this->getDataGenerator();
        $this->course = $dg->create_course();
        $this->scheduler = $dg->create_module('scheduler', ['course' => $this->course->id]);

        $this->studenta = $dg->create_user(['firstname' => 'Alice', 'lastname' => 'Anders']);
        $this->studentb = $dg->create_user(['firstname' => 'Bruno', 'lastname' => 'Barros']);
        $this->teacher = $dg->create_user();
        $dg->enrol_user($this->studenta->id, $this->course->id, 'student');
        $dg->enrol_user($this->studentb->id, $this->course->id, 'student');
        $dg->enrol_user($this->teacher->id, $this->course->id, 'teacher');

        $this->groupa = $dg->create_group(['courseid' => $this->course->id]);
        $this->groupb = $dg->create_group(['courseid' => $this->course->id]);
        $dg->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->studenta->id]);
        $dg->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->teacher->id]);
        $dg->create_group_member(['groupid' => $this->groupb->id, 'userid' => $this->studentb->id]);
    }

    /**
     * Call the web service as the current user, through the external API as an ajax request does.
     *
     * @param int $schedulerid The scheduler id posted.
     * @param int|null $groupids The group id posted.
     * @param string $query The query posted.
     * @return array The external API response: error, exception, data.
     */
    private function call(int $schedulerid, ?int $groupids = null, string $query = ''): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function('mod_scheduler_studentid', [
            'query' => $query,
            'scheduler' => $schedulerid,
            'groupids' => $groupids,
        ], true);
    }

    /**
     * The ids returned by an accepted call.
     *
     * @param array $response The external API response.
     * @return int[] Sorted user ids.
     */
    private function ids(array $response): array {
        $this->assertFalse($response['error'], json_encode($response['exception'] ?? null));
        $ids = array_map(fn($row) => (int) $row['id'], $response['data']);
        sort($ids);
        return $ids;
    }

    /**
     * Assert a refused call carries no student data.
     *
     * @param array $response The external API response.
     * @param string $errorcode The expected error code.
     */
    private function assert_refused(array $response, string $errorcode): void {
        $this->assertTrue($response['error']);
        $this->assertEquals($errorcode, $response['exception']->errorcode);
        $this->assertArrayNotHasKey('data', $response);
    }

    /**
     * The non-editing teacher of the course gets the course's students (the control of every refusal).
     */
    public function test_teacher_of_the_course_is_accepted(): void {
        $this->setUser($this->teacher);

        $ids = $this->ids($this->call((int) $this->scheduler->id));

        $expected = [(int) $this->studenta->id, (int) $this->studentb->id];
        sort($expected);
        $this->assertEquals($expected, $ids);
    }

    /**
     * The query narrows the answer to matching full names.
     */
    public function test_query_filters_by_full_name(): void {
        $this->setUser($this->teacher);

        $this->assertEquals([(int) $this->studenta->id], $this->ids($this->call((int) $this->scheduler->id, null, 'alice')));
    }

    /**
     * A user enrolled only in another course is refused by the context validation.
     */
    public function test_student_of_another_course_is_refused(): void {
        $dg = $this->getDataGenerator();
        $other = $dg->create_course();
        $outsider = $dg->create_user();
        $dg->enrol_user($outsider->id, $other->id, 'editingteacher');
        $this->setUser($outsider);

        $this->assert_refused($this->call((int) $this->scheduler->id), 'requireloginerror');
    }

    /**
     * A student of the course holds no slot-editing capability and is refused.
     */
    public function test_student_of_the_course_is_refused(): void {
        $this->setUser($this->studenta);

        $this->assert_refused($this->call((int) $this->scheduler->id), 'nopermissions');
    }

    /**
     * The guest user is refused, even in a course open to guests.
     */
    public function test_guest_is_refused(): void {
        global $DB;

        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['id' => $instance->id]);
        $this->setGuestUser();

        $response = $this->call((int) $this->scheduler->id);

        $this->assertTrue($response['error']);
        $this->assertArrayNotHasKey('data', $response);
    }

    /**
     * A hidden activity is refused to the non-editing teacher, as core's validate_context() decides.
     */
    public function test_hidden_activity_is_refused_to_a_teacher_without_viewhidden(): void {
        global $DB;

        set_coursemodule_visible((int) $this->scheduler->cmid, 0);
        $teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability(
            'moodle/course:viewhiddenactivities',
            CAP_PROHIBIT,
            $teacherrole,
            \context_course::instance((int) $this->course->id)->id
        );
        $this->setUser($this->teacher);

        $this->assert_refused($this->call((int) $this->scheduler->id), 'requireloginerror');
    }

    /**
     * A teacher whose enrolment is suspended keeps the role but is refused.
     */
    public function test_teacher_with_suspended_enrolment_is_refused(): void {
        global $DB;

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->teacher->id]);
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['id' => $instance->id]);
        $this->setUser($this->teacher);

        $response = $this->call((int) $this->scheduler->id);

        $this->assertTrue($response['error']);
        $this->assertArrayNotHasKey('data', $response);
    }

    /**
     * In separate groups, a teacher without accessallgroups gets only the students of their own groups.
     */
    public function test_separate_groups_limit_the_answer_to_the_teachers_groups(): void {
        global $DB;

        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->scheduler->cmid]);
        $this->setUser($this->teacher);

        $this->assertEquals([(int) $this->studenta->id], $this->ids($this->call((int) $this->scheduler->id)));
        $this->assertEquals(
            [(int) $this->studenta->id],
            $this->ids($this->call((int) $this->scheduler->id, (int) $this->groupa->id))
        );
    }

    /**
     * In separate groups, a posted group outside the teacher's groups gets the answer of a group of another course,
     * so its members never leak and no group of the course is told apart from a foreign one; the teacher's own
     * group narrows the answer to its members.
     */
    public function test_posted_group_outside_the_teachers_groups_is_refused_as_foreign(): void {
        global $DB;

        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->scheduler->cmid]);
        $this->setUser($this->teacher);

        $this->assert_refused($this->call((int) $this->scheduler->id, (int) $this->groupb->id), 'invalidgroupid');
        $this->assertEquals(
            [(int) $this->studenta->id],
            $this->ids($this->call((int) $this->scheduler->id, (int) $this->groupa->id))
        );

        // Control: the same post is accepted outside separate groups, where nothing bounds the teacher.
        $DB->set_field('course_modules', 'groupmode', VISIBLEGROUPS, ['id' => $this->scheduler->cmid]);
        $this->assertEquals(
            [(int) $this->studentb->id],
            $this->ids($this->call((int) $this->scheduler->id, (int) $this->groupb->id))
        );
    }

    /**
     * A posted group of another course is refused even to an editing teacher who sees all groups.
     */
    public function test_posted_group_of_another_course_is_refused(): void {
        $dg = $this->getDataGenerator();
        $editor = $dg->create_user();
        $dg->enrol_user($editor->id, $this->course->id, 'editingteacher');
        $other = $dg->create_course();
        $foreign = $dg->create_group(['courseid' => $other->id]);
        $this->setUser($editor);

        $this->assert_refused($this->call((int) $this->scheduler->id, (int) $foreign->id), 'invalidgroupid');

        // Control: a group of the course narrows the answer.
        $this->assertEquals(
            [(int) $this->studentb->id],
            $this->ids($this->call((int) $this->scheduler->id, (int) $this->groupb->id))
        );
    }
}
