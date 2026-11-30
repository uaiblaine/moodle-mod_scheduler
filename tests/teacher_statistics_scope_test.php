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
 * Tests of the teacher scope of the statistics screen.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversClass;
use mod_scheduler\local\teacher\rules;
use mod_scheduler\local\teacher\statistics;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\scheduler_permissions;

/**
 * Teachers 1 and 2 (non-editing: neither manageallappointments nor canseeotherteachersbooking) and the editing
 * teacher. Teacher 1 has a slot booked by student 1 (attended) and a free slot; teacher 2 has a slot at the same
 * start time booked by student 2 (not attended) and a free slot. Each figure is read through the statistics object
 * viewstatistics.php builds for the viewer.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(statistics::class)]
final class teacher_statistics_scope_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler */
    private $scheduler;
    /** @var \stdClass non-editing teacher 1 */
    private $teacher1;
    /** @var \stdClass non-editing teacher 2 */
    private $teacher2;
    /** @var \stdClass editing teacher */
    private $editor;
    /** @var \stdClass student booked with teacher 1 */
    private $student1;
    /** @var \stdClass student booked with teacher 2 */
    private $student2;

    /**
     * Create the course, users, scheduler and slots.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher1 = $gen->create_and_enrol($this->course, 'teacher');
        $this->teacher2 = $gen->create_and_enrol($this->course, 'teacher');
        $this->editor = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->student1 = $gen->create_and_enrol($this->course, 'student');
        $this->student2 = $gen->create_and_enrol($this->course, 'student');
        $instance = $gen->create_module('scheduler', ['course' => $this->course->id]);
        $this->scheduler = scheduler::load_by_id($instance->id);

        $start = time() + DAYSECS;
        $this->make_slot($this->teacher1, $start, $this->student1, 1);
        $this->make_slot($this->teacher1, $start + HOURSECS);
        $this->make_slot($this->teacher2, $start, $this->student2, 0);
        $this->make_slot($this->teacher2, $start + 2 * HOURSECS);
    }

    /**
     * Create a slot, booked by one student or free.
     *
     * @param \stdClass $teacher
     * @param int $starttime
     * @param \stdClass|null $student
     * @param int $attended
     * @return slot
     */
    private function make_slot(\stdClass $teacher, int $starttime, ?\stdClass $student = null, int $attended = 0): slot {
        $slot = new slot($this->scheduler);
        $slot->teacherid = $teacher->id;
        $slot->starttime = $starttime;
        $slot->duration = 15;
        $slot->exclusivity = 0;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $this->scheduler->visibility;
        if ($student) {
            $app = $slot->create_appointment();
            $app->studentid = $student->id;
            $app->attended = $attended;
        }
        $slot->save();
        return $slot;
    }

    /**
     * The statistics viewstatistics.php builds for a viewer, with the page's group scope.
     *
     * @param \stdClass $viewer
     * @return array [statistics, attendees keyed by id]
     */
    private function stats_for(\stdClass $viewer): array {
        $this->setUser($viewer);
        $rules = rules::for_current_user($this->scheduler);
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $viewer->id);
        $stats = new statistics($this->scheduler, $permissions, (int) $viewer->id, $rules->get_visible_group_ids(0));
        return [$stats, $rules->get_students_in_scope(0)];
    }

    /**
     * A teacher who may not see other teachers' slots gets the figures of their own slots only, in every tab; the
     * editing teacher gets every teacher's.
     */
    public function test_figures_follow_the_teacher_scope(): void {
        [$stats, $attendees] = $this->stats_for($this->teacher1);
        $this->assertSame((int) $this->teacher1->id, $stats->get_teacherid());
        $overall = $stats->overall($attendees);
        $this->assertSame(1, $overall->attended);
        $this->assertSame(0, $overall->registered);
        $this->assertSame(1, $overall->freeowned);
        $this->assertSame(0, $overall->freenotowned);
        $this->assertSame([(int) $this->student1->id], array_map('intval', array_keys($stats->student_durations())));
        $this->assertSame([(int) $this->teacher1->id], array_map('intval', array_keys($stats->staff_durations())));
        $sizes = array_map(fn($row) => (int) $row->groupsize, array_values($stats->booked_start_times()));
        $this->assertSame([1], $sizes);

        [$stats, $attendees] = $this->stats_for($this->editor);
        $this->assertNull($stats->get_teacherid());
        $overall = $stats->overall($attendees);
        $this->assertSame(1, $overall->attended);
        $this->assertSame(1, $overall->registered);
        $this->assertSame(0, $overall->freeowned);
        $this->assertSame(2, $overall->freenotowned);
        $this->assertEqualsCanonicalizing(
            [(int) $this->student1->id, (int) $this->student2->id],
            array_map('intval', array_keys($stats->student_durations()))
        );
        $this->assertEqualsCanonicalizing(
            [(int) $this->teacher1->id, (int) $this->teacher2->id],
            array_map('intval', array_keys($stats->staff_durations()))
        );
        $sizes = array_map(fn($row) => (int) $row->groupsize, array_values($stats->booked_start_times()));
        $this->assertSame([2], $sizes);
    }

    /**
     * In separate groups the group breakdown counts the appointments of the visible groups' students: teacher 1 in
     * group A, with student 1 in group A and student 2 in group B both booked into teacher 1's slot, counts one.
     */
    public function test_group_breakdown_filters_by_student(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $groupa = $gen->create_group(['courseid' => $this->course->id]);
        $groupb = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $groupa->id, 'userid' => $this->teacher1->id]);
        $gen->create_group_member(['groupid' => $groupa->id, 'userid' => $this->student1->id]);
        $gen->create_group_member(['groupid' => $groupb->id, 'userid' => $this->student2->id]);
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->scheduler->cmid]);
        $DB->delete_records('scheduler_slots', ['schedulerid' => $this->scheduler->id]);
        $DB->delete_records('scheduler_appointment');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_ALLOW, $roleid, $this->scheduler->get_context()->id);
        accesslib_clear_all_caches_for_unit_testing();

        $slot = $this->make_slot($this->teacher1, time() + DAYSECS, $this->student1);
        $app = $slot->create_appointment();
        $app->studentid = $this->student2->id;
        $app->attended = 0;
        $slot->save();

        $this->setUser($this->teacher1);
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $this->teacher1->id);
        $stats = new statistics($this->scheduler, $permissions, (int) $this->teacher1->id, [(int) $groupa->id]);
        $this->assertNull($stats->get_teacherid());
        $sizes = array_map(fn($row) => (int) $row->groupsize, array_values($stats->booked_start_times()));
        $this->assertSame([1], $sizes);

        // Control: with every group visible, both appointments count.
        $stats = new statistics($this->scheduler, $permissions, (int) $this->teacher1->id, null);
        $sizes = array_map(fn($row) => (int) $row->groupsize, array_values($stats->booked_start_times()));
        $this->assertSame([2], $sizes);
    }
}
