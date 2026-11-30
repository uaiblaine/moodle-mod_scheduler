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
 * Tests of the group scope of the teacher-side screens in separate groups mode: statistics, export and overview.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use mod_scheduler\local\teacher\overview;
use mod_scheduler\local\teacher\rules;
use mod_scheduler\local\teacher\statistics;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\scheduler_permissions;

/**
 * A non-editing teacher in no group, one in group A, and an editing teacher (accessallgroups) in a scheduler in
 * separate groups mode; group A holds teacher A and student A, group B teacher B and student B. Every teacher may see
 * other teachers' bookings, so only the group rule tells them apart.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(rules::class)]
#[CoversClass(statistics::class)]
#[CoversClass(overview::class)]
#[CoversClass(\scheduler_export::class)]
#[CoversFunction('scheduler_export_request')]
final class teacher_group_scope_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler in separate groups mode */
    private $scheduler;
    /** @var \stdClass group A */
    private $groupa;
    /** @var \stdClass group B */
    private $groupb;
    /** @var \stdClass non-editing teacher in no group */
    private $nogroup;
    /** @var \stdClass non-editing teacher in group A */
    private $teachera;
    /** @var \stdClass non-editing teacher in group B */
    private $teacherb;
    /** @var \stdClass editing teacher in no group */
    private $editor;
    /** @var \stdClass student in group A */
    private $studenta;
    /** @var \stdClass student in group B */
    private $studentb;
    /** @var slot slot of teacher A booked by student A */
    private $slota;
    /** @var slot slot of teacher B booked by student B */
    private $slotb;

    /**
     * Create the course, groups, users, scheduler and slots.
     */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/exportlib.php');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->nogroup = $gen->create_and_enrol($this->course, 'teacher');
        $this->teachera = $gen->create_and_enrol($this->course, 'teacher');
        $this->teacherb = $gen->create_and_enrol($this->course, 'teacher');
        $this->editor = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->studenta = $gen->create_and_enrol($this->course, 'student');
        $this->studentb = $gen->create_and_enrol($this->course, 'student');
        $this->groupa = $gen->create_group(['courseid' => $this->course->id]);
        $this->groupb = $gen->create_group(['courseid' => $this->course->id]);
        $memberships = [
            [$this->groupa, $this->teachera],
            [$this->groupa, $this->studenta],
            [$this->groupb, $this->teacherb],
            [$this->groupb, $this->studentb],
        ];
        foreach ($memberships as [$group, $user]) {
            $gen->create_group_member(['groupid' => $group->id, 'userid' => $user->id]);
        }

        $instance = $gen->create_module('scheduler', ['course' => $this->course->id], ['groupmode' => SEPARATEGROUPS]);
        $this->scheduler = scheduler::load_by_id($instance->id);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_ALLOW, $roleid, $this->scheduler->get_context()->id);
        accesslib_clear_all_caches_for_unit_testing();

        $this->slota = $this->make_slot($this->scheduler, $this->teachera, [$this->studenta]);
        $this->slotb = $this->make_slot($this->scheduler, $this->teacherb, [$this->studentb]);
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
        foreach ($students as $student) {
            $slot->create_appointment()->studentid = $student->id;
        }
        $slot->save();
        return $scheduler->get_slot($slot->id);
    }

    /**
     * The rules of a user, set as the current user.
     *
     * @param \stdClass $user
     * @return rules
     */
    private function rules_for(\stdClass $user): rules {
        $this->setUser($user);
        return rules::for_current_user($this->scheduler);
    }

    /**
     * The active group core reports to the current user, as the screens read it.
     *
     * @return int
     */
    private function activegroup(): int {
        return (int) groups_get_activity_group($this->scheduler->get_cm(), true);
    }

    /**
     * Core reports "all groups" to a teacher in no group, and the rules bound them to nobody.
     */
    public function test_visible_groups(): void {
        $rules = $this->rules_for($this->nogroup);
        $this->assertSame(0, $this->activegroup());
        $this->assertSame([], $rules->get_visible_group_ids($this->activegroup()));
        $this->assertSame([], $rules->get_group_restriction());

        $rules = $this->rules_for($this->teachera);
        $this->assertSame((int) $this->groupa->id, $this->activegroup());
        $this->assertSame([(int) $this->groupa->id], $rules->get_visible_group_ids($this->activegroup()));
        $this->assertSame([], $rules->get_visible_group_ids((int) $this->groupb->id));

        $rules = $this->rules_for($this->editor);
        $this->assertSame(0, $this->activegroup());
        $this->assertNull($rules->get_visible_group_ids(0));
        $this->assertSame([(int) $this->groupb->id], $rules->get_visible_group_ids((int) $this->groupb->id));
    }

    /**
     * Statistics: the students counted and the breakdown condition follow the visible groups.
     */
    public function test_statistics_scope(): void {
        global $DB;
        $count = function (?array $groupids): int {
            global $DB;
            [$sql, $params] = statistics::group_condition($groupids, 'a.studentid');
            return $DB->count_records_sql(
                "SELECT COUNT(1) FROM {scheduler_appointment} a JOIN {scheduler_slots} s ON s.id = a.slotid
                  WHERE s.schedulerid = :sid AND $sql",
                ['sid' => $this->scheduler->id] + $params
            );
        };

        $rules = $this->rules_for($this->nogroup);
        $this->assertSame([], array_keys($rules->get_students_in_scope($this->activegroup())));
        $this->assertSame(0, $count($rules->get_visible_group_ids($this->activegroup())));

        $rules = $this->rules_for($this->teachera);
        $this->assertSame([(int) $this->studenta->id], array_keys($rules->get_students_in_scope($this->activegroup())));
        $this->assertSame(1, $count($rules->get_visible_group_ids($this->activegroup())));

        $rules = $this->rules_for($this->editor);
        $this->assertEqualsCanonicalizing(
            [(int) $this->studenta->id, (int) $this->studentb->id],
            array_keys($rules->get_students_in_scope($this->activegroup()))
        );
        $this->assertSame(2, $count($rules->get_visible_group_ids($this->activegroup())));
        $this->assertSame(2, $DB->count_records('scheduler_appointment'));
    }

    /**
     * The student ids an export of every teacher's slots writes for the current user.
     *
     * @return int[] sorted
     */
    private function exported_students(): array {
        $data = (object) ['includewhom' => 'all', 'field-studentfullname' => 1];
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $GLOBALS['USER']->id);
        $request = scheduler_export_request($this->scheduler, $permissions, $data, $this->activegroup());
        $this->assertSame(0, $request->userid);

        $canvas = new class extends \scheduler_html_canvas {
            /** @var array student ids written */
            public $students = [];
        };
        $export = new class ($canvas) extends \scheduler_export {
            /**
             * Record the student of each row instead of writing it.
             *
             * @param int $row
             * @param slot $slot
             * @param mixed $appointment
             * @param array $fields
             * @param bool $includeslotfields
             * @param bool $multiple
             */
            protected function write_row(
                $row,
                slot $slot,
                $appointment,
                array $fields,
                $includeslotfields = true,
                $multiple = false
            ) {
                if ($appointment) {
                    $this->canvas->students[] = (int) $appointment->studentid;
                }
            }
        };
        $export->build($this->scheduler, $request->fields, 'onelineperappointment', 0, $request->groups, 0, true, false);
        sort($canvas->students);
        return $canvas->students;
    }

    /**
     * Export of every teacher's slots: nobody for a teacher in no group, group A for teacher A, all for the editor.
     */
    public function test_export_all_scope(): void {
        $this->setUser($this->nogroup);
        $this->assertSame([], $this->exported_students());

        $this->setUser($this->teachera);
        $this->assertSame([(int) $this->studenta->id], $this->exported_students());

        $this->setUser($this->editor);
        $expected = [(int) $this->studenta->id, (int) $this->studentb->id];
        sort($expected);
        $this->assertSame($expected, $this->exported_students());
    }

    /**
     * Export: 'all' is refused without the right to see every slot, the form offers it under the same rule, and a
     * posted field that is not available is dropped.
     */
    public function test_export_request_refusals(): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/scheduler/exportform.php');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        $contextid = $this->scheduler->get_context()->id;
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_INHERIT, $roleid, $contextid, true);
        accesslib_clear_all_caches_for_unit_testing();

        $this->setUser($this->teachera);
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $this->teachera->id);
        try {
            scheduler_export_request($this->scheduler, $permissions, (object) ['includewhom' => 'all'], 0);
            $this->fail('Expected the nopermissions refusal');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $request = scheduler_export_request($this->scheduler, $permissions, (object) ['includewhom' => 'me'], 0);
        $this->assertSame((int) $this->teachera->id, $request->userid);

        $form = new \scheduler_export_form(new \moodle_url('/mod/scheduler/view.php'), $this->scheduler);
        $this->assertStringNotContainsString('name="includewhom"', $form->render());
        $this->setUser($this->editor);
        $form = new \scheduler_export_form(new \moodle_url('/mod/scheduler/view.php'), $this->scheduler);
        $this->assertStringContainsString('name="includewhom"', $form->render());

        // An identity field the site does not show is dropped from the post; one it shows is kept.
        set_config('showuseridentity', '');
        $permissions = new scheduler_permissions($this->scheduler->get_context(), $this->editor->id);
        $data = (object) ['field-studentemail' => 1, 'field-studentfullname' => 1];
        $ids = array_map(fn($f) => $f->get_id(), scheduler_export_request($this->scheduler, $permissions, $data, 0)->fields);
        $this->assertSame(['studentfullname'], $ids);
        set_config('showuseridentity', 'email');
        $ids = array_map(fn($f) => $f->get_id(), scheduler_export_request($this->scheduler, $permissions, $data, 0)->fields);
        $this->assertContains('studentemail', $ids);
    }

    /**
     * Overview rows of another teacher: none for a teacher in no group, their group only for teacher A, all for the
     * editor; the viewer's own slot is kept whatever the student's group.
     */
    public function test_overview_rows_scope(): void {
        $rowsof = function (\stdClass $viewer, \stdClass $teacher): array {
            $this->setUser($viewer);
            $teacherid = (int) $teacher->id;
            $rows = overview::get_rows($this->scheduler, 'activity', $teacherid, '', (int) $viewer->id, $this->activegroup());
            return array_map(fn($row) => (int) $row->studentid, array_values($rows));
        };

        $this->assertSame([], $rowsof($this->nogroup, $this->teachera));
        $this->assertSame([(int) $this->studenta->id], $rowsof($this->teachera, $this->teachera));
        $this->assertSame([], $rowsof($this->teachera, $this->teacherb));
        $this->assertSame([(int) $this->studentb->id], $rowsof($this->editor, $this->teacherb));

        // The viewer's own slot booked by a student of another group stays listed for them.
        $this->make_slot($this->scheduler, $this->nogroup, [$this->studentb]);
        $this->assertSame([(int) $this->studentb->id], $rowsof($this->nogroup, $this->nogroup));
    }

    /**
     * Another teacher's rows of a second activity in separate groups are bounded by the viewer's groups there: teacher A
     * sees the booking of student A, not that of student B; the editing teacher sees both.
     */
    public function test_overview_rows_of_another_activity_follow_its_groups(): void {
        global $DB;

        $instance = $this->getDataGenerator()->create_module(
            'scheduler',
            ['course' => $this->course->id],
            ['groupmode' => SEPARATEGROUPS]
        );
        $second = scheduler::load_by_id($instance->id);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_ALLOW, $roleid, $second->get_context()->id);
        accesslib_clear_all_caches_for_unit_testing();
        $slot = $this->make_slot($second, $this->teacherb, [$this->studenta, $this->studentb]);

        $rowsof = function (\stdClass $viewer) use ($slot): array {
            $this->setUser($viewer);
            $rows = overview::get_rows(
                $this->scheduler,
                'course',
                (int) $this->teacherb->id,
                '',
                (int) $viewer->id,
                $this->activegroup()
            );
            $rows = array_filter($rows, fn($row) => (int) $row->sid === (int) $slot->id);
            $ids = array_map(fn($row) => (int) $row->studentid, array_values($rows));
            sort($ids);
            return $ids;
        };

        $this->assertSame([(int) $this->studenta->id], $rowsof($this->teachera));
        $expected = [(int) $this->studenta->id, (int) $this->studentb->id];
        sort($expected);
        $this->assertSame($expected, $rowsof($this->editor));
    }

    /**
     * An export of the user's group keeps, in a slot booked across groups, only the appointments of that group's
     * students; the editing teacher's export of every group keeps both.
     */
    public function test_export_keeps_only_the_appointments_of_the_groups(): void {
        $this->make_slot($this->scheduler, $this->teachera, [$this->studenta, $this->studentb]);

        $this->setUser($this->teachera);
        $this->assertSame([(int) $this->studenta->id, (int) $this->studenta->id], $this->exported_students());

        $this->setUser($this->editor);
        $expected = [(int) $this->studenta->id, (int) $this->studenta->id, (int) $this->studentb->id, (int) $this->studentb->id];
        sort($expected);
        $this->assertSame($expected, $this->exported_students());
    }
}
