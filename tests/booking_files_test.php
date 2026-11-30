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
 * Tests of file serving and file browsing of the scheduler's appointment and slot files.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/scheduler/lib.php');

/**
 * Tests of {@see scheduler_pluginfile_resolve()}, {@see scheduler_pluginfile_forcedownload()} and
 * {@see scheduler_get_file_info()}.
 *
 * Fixture: teacher 1 has a slot booked by students 1 and 2; teacher 2 has another slot. Both teachers hold
 * the non-editing teacher role, which has neither manageallappointments nor canseeotherteachersbooking.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('scheduler_pluginfile_resolve')]
#[CoversFunction('scheduler_pluginfile_forcedownload')]
#[CoversFunction('scheduler_get_file_info')]
#[CoversFunction('scheduler_can_read_file')]
final class booking_files_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var \cm_info course module */
    private $cm;
    /** @var \context_module module context */
    private $context;
    /** @var int */
    private $teacher1;
    /** @var int */
    private $teacher2;
    /** @var int */
    private $student1;
    /** @var int */
    private $student2;
    /** @var int */
    private $outsider;
    /** @var int slot of teacher 1 */
    private $slotid;
    /** @var int appointment of student 1 */
    private $app1;

    /**
     * Build the activity, the bookings and one file in every area.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher1 = (int) $gen->create_and_enrol($this->course, 'teacher')->id;
        $this->teacher2 = (int) $gen->create_and_enrol($this->course, 'teacher')->id;
        $this->student1 = (int) $gen->create_and_enrol($this->course, 'student')->id;
        $this->student2 = (int) $gen->create_and_enrol($this->course, 'student')->id;
        $this->outsider = (int) $gen->create_and_enrol($this->course, 'student')->id;

        $start = time() + DAYSECS;
        $scheduler = $gen->create_module('scheduler', [
            'course' => $this->course->id,
            'usenotes' => 3,
            'usebookingform' => 1,
            'uploadmaxfiles' => 2,
        ], [
            'slottimes' => [$start, $start + HOURSECS],
            'slotteachers' => [$this->teacher1, $this->teacher2],
            'slotstudents' => [[$this->student1, $this->student2], []],
        ]);
        $this->cm = get_fast_modinfo($this->course)->get_cm($scheduler->cmid);
        $this->context = \context_module::instance($scheduler->cmid);
        $this->slotid = (int) $DB->get_field(
            'scheduler_slots',
            'id',
            ['schedulerid' => $scheduler->id, 'teacherid' => $this->teacher1]
        );
        $this->app1 = (int) $DB->get_field(
            'scheduler_appointment',
            'id',
            ['slotid' => $this->slotid, 'studentid' => $this->student1]
        );

        foreach (['appointmentnote', 'teachernote', 'studentfiles'] as $area) {
            $this->add_file($area, $this->app1, 'f.html');
        }
        $this->add_file('slotnote', $this->slotid, 'f.html');
        $this->add_file('bookinginstructions', 0, 'f.html');
    }

    /**
     * Store a file.
     *
     * @param string $area
     * @param int $itemid
     * @param string $filename
     */
    private function add_file(string $area, int $itemid, string $filename): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $this->context->id,
            'component' => 'mod_scheduler',
            'filearea' => $area,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
        ], '<script>alert(1)</script>');
    }

    /**
     * Resolve a file as a user, through the access checks of the pluginfile callback.
     *
     * @param int $userid
     * @param string $area
     * @param int $itemid
     * @return \stored_file|null
     */
    private function resolve_as(int $userid, string $area, int $itemid): ?\stored_file {
        $this->setUser($userid);
        return scheduler_pluginfile_resolve($this->course, $this->cm, $this->context, $area, [$itemid, 'f.html']);
    }

    /**
     * Ask the file browser for one file as a user.
     *
     * @param int $userid
     * @param string $area
     * @param int $itemid
     * @return \file_info|null
     */
    private function browse_as(int $userid, string $area, int $itemid): ?\file_info {
        $this->setUser($userid);
        return get_file_browser()->get_file_info($this->context, 'mod_scheduler', $area, $itemid, '/', 'f.html');
    }

    /**
     * Every area a non-XSS user can write is always sent as an attachment; booking instructions keep the requested mode.
     */
    public function test_student_uploads_are_always_downloaded(): void {
        $this->assertTrue(scheduler_pluginfile_forcedownload('studentfiles', false));
        $this->assertTrue(scheduler_pluginfile_forcedownload('studentfiles', true));
        foreach (['slotnote', 'appointmentnote', 'teachernote'] as $area) {
            $this->assertTrue(scheduler_pluginfile_forcedownload($area, false), $area);
        }
        // Control: the area only holders of RISK_XSS write keeps the requested mode.
        $this->assertFalse(scheduler_pluginfile_forcedownload('bookinginstructions', false));
        $this->assertTrue(scheduler_pluginfile_forcedownload('bookinginstructions', true));
    }

    /**
     * A student's uploads reach the student and the slot teacher, not another student of the same slot.
     */
    public function test_student_uploads_are_served_to_the_owner_and_the_teacher_only(): void {
        $this->assertNull($this->resolve_as($this->student2, 'studentfiles', $this->app1));
        $this->assertNull($this->resolve_as($this->teacher2, 'studentfiles', $this->app1));
        $this->assertNotNull($this->resolve_as($this->student1, 'studentfiles', $this->app1));
        $this->assertNotNull($this->resolve_as($this->teacher1, 'studentfiles', $this->app1));
    }

    /**
     * The file browser does not hand out another student's appointment note or another teacher's note.
     */
    public function test_file_browser_applies_the_appointment_rules(): void {
        $this->assertNull($this->browse_as($this->student2, 'appointmentnote', $this->app1));
        $this->assertNotNull($this->browse_as($this->student1, 'appointmentnote', $this->app1));
        $this->assertNotNull($this->browse_as($this->teacher1, 'appointmentnote', $this->app1));

        $this->assertNull($this->browse_as($this->student1, 'teachernote', $this->app1));
        $this->assertNull($this->browse_as($this->teacher2, 'teachernote', $this->app1));
        $this->assertNotNull($this->browse_as($this->teacher1, 'teachernote', $this->app1));
    }

    /**
     * The area listing builds its directory object and lists only what the viewer may see.
     */
    public function test_file_browser_area_listing(): void {
        $this->setUser($this->student2);
        $area = get_file_browser()->get_file_info($this->context, 'mod_scheduler', 'appointmentnote');
        $this->assertInstanceOf(\scheduler_file_info::class, $area);
        $this->assertCount(0, $area->get_children());

        $this->setUser($this->teacher1);
        $area = get_file_browser()->get_file_info($this->context, 'mod_scheduler', 'appointmentnote');
        $this->assertCount(1, $area->get_children());
    }

    /**
     * A slot note of a hidden slot is not served to a student who has not booked it, nor to a teacher who may not see
     * the slot in the teacher view (teacher 2, without canseeotherteachersbooking); the slot's teacher reads it.
     */
    public function test_slot_note_follows_the_slot_visibility(): void {
        global $DB;

        $DB->set_field('scheduler_slots', 'hideuntil', time() + HOURSECS, ['id' => $this->slotid]);

        $this->assertNull($this->resolve_as($this->outsider, 'slotnote', $this->slotid));
        $this->assertNull($this->browse_as($this->outsider, 'slotnote', $this->slotid));
        $this->assertNotNull($this->resolve_as($this->student1, 'slotnote', $this->slotid));
        $this->assertNull($this->resolve_as($this->teacher2, 'slotnote', $this->slotid));
        $this->assertNull($this->browse_as($this->teacher2, 'slotnote', $this->slotid));
        $this->assertNotNull($this->resolve_as($this->teacher1, 'slotnote', $this->slotid));

        // Control: with canseeotherteachersbooking teacher 2 sees the slot in the teacher view, and reads its note.
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_ALLOW, $roleid, $this->context->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertNotNull($this->resolve_as($this->teacher2, 'slotnote', $this->slotid));
        assign_capability('mod/scheduler:canseeotherteachersbooking', CAP_INHERIT, $roleid, $this->context->id, true);
        accesslib_clear_all_caches_for_unit_testing();

        $DB->set_field('scheduler_slots', 'hideuntil', 0, ['id' => $this->slotid]);
        $this->assertNotNull($this->resolve_as($this->outsider, 'slotnote', $this->slotid));
    }

    /**
     * Once the booking period has ended, a student who has not booked a slot no longer reads its note: they could
     * not book it. The student who booked it still does.
     */
    public function test_slot_note_follows_the_booking_period(): void {
        global $DB;

        $schedulerid = (int) $DB->get_field('scheduler_slots', 'schedulerid', ['id' => $this->slotid]);
        $DB->set_field('scheduler', 'bookingend', time() - HOURSECS, ['id' => $schedulerid]);

        $this->assertNull($this->resolve_as($this->outsider, 'slotnote', $this->slotid));
        $this->assertNotNull($this->resolve_as($this->student1, 'slotnote', $this->slotid));

        $DB->set_field('scheduler', 'bookingend', 0, ['id' => $schedulerid]);
        $this->assertNotNull($this->resolve_as($this->outsider, 'slotnote', $this->slotid));
    }

    /**
     * The slot note rule asks the student capability itself: a user who holds no scheduler capability is refused
     * a slot they could otherwise see, a student is not.
     */
    public function test_slot_note_rule_needs_the_student_capability(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/scheduler/lib.php');

        $scheduler = \mod_scheduler\model\scheduler::load_by_coursemodule_id((int) $this->cm->id);
        $slot = $scheduler->get_slot($this->slotid);
        $nobody = (int) $this->getDataGenerator()->create_user()->id;
        $this->getDataGenerator()->enrol_user($nobody, $this->course->id, 0);

        $this->assertTrue($scheduler->is_slot_visible_to_student($slot, $nobody));
        $this->assertFalse(scheduler_can_see_slotnote($scheduler, $slot, $nobody));
        $this->assertTrue(scheduler_can_see_slotnote($scheduler, $slot, $this->outsider));
    }

    /**
     * A student whose enrolment is suspended gets no area listing from the file browser, though the student role
     * is still assigned; an active student gets it.
     */
    public function test_lapsed_student_gets_no_area_listing(): void {
        global $DB;

        $this->setUser($this->student2);
        $this->assertNotNull(get_file_browser()->get_file_info($this->context, 'mod_scheduler', 'appointmentnote'));

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->student2]);
        $this->assertTrue(has_capability('mod/scheduler:appoint', $this->context, $this->student2));
        $this->setUser($this->student2);
        $this->assertNull(get_file_browser()->get_file_info($this->context, 'mod_scheduler', 'appointmentnote'));
    }

    /**
     * Appointment note files and student uploads are served only while the activity uses them.
     */
    public function test_appointment_files_follow_the_activity_settings(): void {
        global $DB;

        $schedulerid = (int) $DB->get_field('scheduler_slots', 'schedulerid', ['id' => $this->slotid]);
        $this->assertNotNull($this->resolve_as($this->student1, 'appointmentnote', $this->app1));
        $this->assertNotNull($this->resolve_as($this->student1, 'studentfiles', $this->app1));

        // Teacher notes only: no appointment notes; no upload allowed.
        $DB->update_record('scheduler', (object) ['id' => $schedulerid, 'usenotes' => 2, 'uploadmaxfiles' => 0]);

        $this->assertNull($this->resolve_as($this->student1, 'appointmentnote', $this->app1));
        $this->assertNull($this->resolve_as($this->student1, 'studentfiles', $this->app1));
        $this->assertNull($this->resolve_as($this->teacher1, 'appointmentnote', $this->app1));
        $this->assertNull($this->resolve_as($this->teacher1, 'studentfiles', $this->app1));
        $this->assertNotNull($this->resolve_as($this->teacher1, 'teachernote', $this->app1));
    }

    /**
     * A user enrolled without a role who holds a role with only the given scheduler capability.
     *
     * @param string $capability
     * @return int
     */
    private function create_holder_of(string $capability): int {
        $gen = $this->getDataGenerator();
        $user = $gen->create_user();
        $gen->enrol_user($user->id, $this->course->id, 0);
        $roleid = $gen->create_role();
        assign_capability($capability, CAP_ALLOW, $roleid, \context_system::instance()->id);
        role_assign($roleid, $user->id, $this->context->id);
        return (int) $user->id;
    }

    /**
     * The file browser and the pluginfile callback give every user the same answer for every file: one rule.
     */
    public function test_file_browser_and_pluginfile_agree(): void {
        $actors = [
            'teacher1' => $this->teacher1,
            'teacher2' => $this->teacher2,
            'student1' => $this->student1,
            'student2' => $this->student2,
            'outsider' => $this->outsider,
            'manageall' => $this->create_holder_of('mod/scheduler:manageallappointments'),
            'seeothers' => $this->create_holder_of('mod/scheduler:canseeotherteachersbooking'),
            'editingteacher' => (int) $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id,
        ];
        $files = [
            'slotnote' => $this->slotid,
            'appointmentnote' => $this->app1,
            'teachernote' => $this->app1,
            'bookinginstructions' => 0,
        ];

        foreach ($actors as $name => $userid) {
            foreach ($files as $area => $itemid) {
                $browsed = $this->browse_as($userid, $area, $itemid) !== null;
                $served = $this->resolve_as($userid, $area, $itemid) !== null;
                $this->assertSame($browsed, $served, "{$name} {$area}");
            }
        }

        // The holder of manageallappointments alone reads every appointment's files, through both doors.
        $this->assertNotNull($this->resolve_as($actors['manageall'], 'teachernote', $this->app1));
        $this->assertNotNull($this->resolve_as($actors['manageall'], 'studentfiles', $this->app1));
        // A user with no scheduler capability reads nothing.
        $nobody = (int) $this->getDataGenerator()->create_user()->id;
        $this->getDataGenerator()->enrol_user($nobody, $this->course->id, 0);
        foreach ($files as $area => $itemid) {
            $this->assertNull($this->resolve_as($nobody, $area, $itemid), $area);
            $this->assertNull($this->browse_as($nobody, $area, $itemid), $area);
        }
    }
}
