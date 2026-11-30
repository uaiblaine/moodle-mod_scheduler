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
 * Tests of the appointment overview (datelist) and the overall statistics.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversClass;
use mod_scheduler\local\teacher\overview;
use mod_scheduler\local\teacher\statistics;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;

/**
 * Tests of {@see overview} and {@see statistics}.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(overview::class)]
#[CoversClass(statistics::class)]
final class teacher_overview_test extends \advanced_testcase {
    /** @var \stdClass non-editing teacher */
    private $teacher;
    /** @var \stdClass second non-editing teacher */
    private $teacher2;
    /** @var \stdClass editing teacher */
    private $editor;
    /** @var \stdClass student */
    private $student;
    /** @var \stdClass course of the page */
    private $course;

    /**
     * Create the users and the course of the page.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'teacher');
        $this->teacher2 = $gen->create_and_enrol($this->course, 'teacher');
        $this->editor = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->student = $gen->create_and_enrol($this->course, 'student', ['department' => 'R&D']);
    }

    /**
     * Create a scheduler.
     *
     * @param \stdClass $course
     * @param array $record
     * @return scheduler
     */
    private function make_scheduler(\stdClass $course, array $record = []): scheduler {
        $instance = $this->getDataGenerator()->create_module('scheduler', array_merge(['course' => $course->id], $record));
        return scheduler::load_by_id($instance->id);
    }

    /**
     * Create a slot with bookings.
     *
     * @param scheduler $scheduler
     * @param int $teacherid
     * @param int[] $studentids
     * @param int[] $attended attended flag per student
     * @return slot
     */
    private function make_slot(scheduler $scheduler, int $teacherid, array $studentids, array $attended = []): slot {
        $slot = new slot($scheduler);
        $slot->teacherid = $teacherid;
        $slot->starttime = time() + DAYSECS;
        $slot->duration = 15;
        $slot->exclusivity = 0;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $scheduler->visibility;
        foreach ($studentids as $i => $studentid) {
            $app = $slot->create_appointment();
            $app->studentid = $studentid;
            $app->attended = $attended[$i] ?? 0;
            $app->teachernote = 'confidential';
            $app->teachernoteformat = FORMAT_HTML;
        }
        $slot->save();
        return $scheduler->get_slot($slot->id);
    }

    /**
     * Override a capability for an archetype role in a context (prohibit by default).
     *
     * @param string $capability
     * @param string $archetype
     * @param \context $context
     * @param int $permission CAP_PROHIBIT or CAP_ALLOW
     */
    private function prohibit(string $capability, string $archetype, \context $context, int $permission = CAP_PROHIBIT): void {
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => $archetype]);
        assign_capability($capability, $permission, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
    }

    /**
     * Slot ids of the overview rows.
     *
     * @param array $rows
     * @return int[]
     */
    private static function slot_ids(array $rows): array {
        $ids = array_map(fn($row) => (int) $row->sid, $rows);
        sort($ids);
        return $ids;
    }

    /**
     * M9: the scope and the other-teacher choice are decided in the activity's own context.
     */
    public function test_scope_and_teacher_decided_in_activity_context(): void {
        $scheduler = $this->make_scheduler($this->course);
        $context = $scheduler->get_context();

        $this->setUser($this->teacher);
        $this->assertSame('site', overview::resolve_scope($context, 'site'));
        $this->assertSame('activity', overview::resolve_scope($context, 'elsewhere'));
        $this->assertSame(0, overview::resolve_teacherid($context, (int) $this->teacher2->id));

        $this->setUser($this->editor);
        $this->assertSame((int) $this->teacher2->id, overview::resolve_teacherid($context, (int) $this->teacher2->id));

        // A capability prohibited in the activity is not regained from the course or system context.
        $this->prohibit('mod/scheduler:canseeotherteachersbooking', 'editingteacher', $context);
        $this->prohibit('mod/scheduler:seeoverviewoutsideactivity', 'editingteacher', $context);
        $this->setUser($this->editor);
        $this->assertSame(0, overview::resolve_teacherid($context, (int) $this->teacher2->id));
        $this->assertSame('activity', overview::resolve_scope($context, 'course'));
    }

    /**
     * M9: rows of other courses and activities are kept only where the viewer may see them now.
     */
    public function test_rows_follow_access_in_each_activity(): void {
        $gen = $this->getDataGenerator();
        $scheduler = $this->make_scheduler($this->course);
        $own = $this->make_slot($scheduler, (int) $this->teacher->id, [(int) $this->student->id]);
        $others = $this->make_slot($scheduler, (int) $this->teacher2->id, [(int) $this->student->id]);

        // A course the teacher has left.
        $left = $gen->create_course();
        $gen->enrol_user($this->student->id, $left->id, 'student');
        $leftslot = $this->make_slot($this->make_scheduler($left), (int) $this->teacher->id, [(int) $this->student->id]);
        $leftothers = $this->make_slot($this->make_scheduler($left), (int) $this->teacher2->id, [(int) $this->student->id]);

        // A course where the teacher is now a student.
        $demoted = $gen->create_course();
        $gen->enrol_user($this->teacher->id, $demoted->id, 'student');
        $demotedslot = $this->make_slot($this->make_scheduler($demoted), (int) $this->teacher->id, [(int) $this->student->id]);

        // A hidden activity in a course where hidden activities are not visible to the teacher.
        $hiddencourse = $gen->create_course();
        $gen->enrol_user($this->teacher->id, $hiddencourse->id, 'teacher');
        $hidden = $this->make_scheduler($hiddencourse);
        set_coursemodule_visible($hidden->cmid, 0);
        $this->prohibit('moodle/course:viewhiddenactivities', 'teacher', \context_course::instance($hiddencourse->id));
        $hiddenslot = $this->make_slot($hidden, (int) $this->teacher->id, [(int) $this->student->id]);

        $this->setUser($this->teacher);
        $rows = overview::get_rows($scheduler, 'site', 0, '', (int) $this->teacher->id);
        $this->assertSame([(int) $own->id], self::slot_ids($rows));

        // Control: the hidden activity's slot comes back once the teacher may see hidden activities there.
        $this->prohibit('moodle/course:viewhiddenactivities', 'teacher', \context_course::instance($hiddencourse->id), CAP_ALLOW);
        get_fast_modinfo(0, 0, true);
        $rows = overview::get_rows($scheduler, 'site', 0, '', (int) $this->teacher->id);
        $expected = self::slot_ids([(object) ['sid' => $own->id], (object) ['sid' => $hiddenslot->id]]);
        $this->assertSame($expected, self::slot_ids($rows));

        // Another teacher's rows: only in activities where the viewer may see other teachers' bookings.
        $this->setUser($this->editor);
        $rows = overview::get_rows($scheduler, 'site', (int) $this->teacher2->id, '', (int) $this->editor->id);
        $this->assertSame([(int) $others->id], self::slot_ids($rows));
        $this->assertNotContains((int) $leftothers->id, self::slot_ids($rows));
        $this->assertNotContains((int) $leftslot->id, self::slot_ids($rows));
        $this->assertNotContains((int) $demotedslot->id, self::slot_ids($rows));

        // Each row carries its own activity's context and scheduler, for formatting its notes.
        $row = reset($rows);
        $this->assertSame((int) $scheduler->get_context()->id, (int) $row->context->id);
        $this->assertSame((int) $scheduler->id, (int) $row->scheduler->id);
    }

    /**
     * Another teacher's rows of a second activity need canseeotherteachersbooking there: holding manage in that
     * activity is not enough. Once the capability is allowed there, its rows are listed.
     */
    public function test_other_teachers_rows_need_the_capability_in_their_activity(): void {
        $scheduler = $this->make_scheduler($this->course);
        $second = $this->make_scheduler($this->course);
        $here = $this->make_slot($scheduler, (int) $this->teacher2->id, [(int) $this->student->id]);
        $there = $this->make_slot($second, (int) $this->teacher2->id, [(int) $this->student->id]);
        $this->prohibit('mod/scheduler:canseeotherteachersbooking', 'editingteacher', $second->get_context());

        $this->setUser($this->editor);
        $rows = overview::get_rows($scheduler, 'course', (int) $this->teacher2->id, '', (int) $this->editor->id);
        $this->assertSame([(int) $here->id], self::slot_ids($rows));

        $this->prohibit('mod/scheduler:canseeotherteachersbooking', 'editingteacher', $second->get_context(), CAP_INHERIT);
        $rows = overview::get_rows($scheduler, 'course', (int) $this->teacher2->id, '', (int) $this->editor->id);
        $expected = self::slot_ids([(object) ['sid' => $here->id], (object) ['sid' => $there->id]]);
        $this->assertSame($expected, self::slot_ids($rows));
    }

    /**
     * M9: the department is shown only where it is an identity field, and escaped.
     */
    public function test_department_follows_identity_fields(): void {
        $scheduler = $this->make_scheduler($this->course);
        $this->make_slot($scheduler, (int) $this->teacher->id, [(int) $this->student->id]);
        $this->setUser($this->teacher);

        set_config('showuseridentity', 'email');
        $rows = overview::get_rows($scheduler, 'activity', 0, '', (int) $this->teacher->id);
        $this->assertSame('', reset($rows)->departmentdisplay);

        set_config('showuseridentity', 'email,department');
        $rows = overview::get_rows($scheduler, 'activity', 0, '', (int) $this->teacher->id);
        $this->assertSame('R&amp;D', reset($rows)->departmentdisplay);

        // The table's sort clauses name the query's column aliases.
        foreach (['studentfullname DESC', 'courseshort ASC, starttime DESC', 'studentdepartment ASC, grade DESC'] as $sort) {
            $this->assertCount(1, overview::get_rows($scheduler, 'site', 0, $sort, (int) $this->teacher->id));
        }
    }

    /**
     * Overall statistics count each student once and only among the students listed.
     */
    public function test_overall_counts(): void {
        $gen = $this->getDataGenerator();
        $scheduler = $this->make_scheduler($this->course);
        $student2 = $gen->create_and_enrol($this->course, 'student');
        $student3 = $gen->create_and_enrol($this->course, 'student');
        $this->make_slot($scheduler, (int) $this->teacher->id, [(int) $this->student->id, (int) $student2->id], [1, 0]);
        $this->make_slot($scheduler, (int) $this->teacher->id, [(int) $this->student->id, (int) $student3->id], [0, 1]);

        $attendees = [$this->student->id => $this->student, $student2->id => $student2];
        $counts = statistics::overall_counts($scheduler, $attendees);
        $this->assertSame(1, $counts->attended);
        $this->assertSame(1, $counts->registered);
    }
}
