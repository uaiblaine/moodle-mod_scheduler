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
 * Every door that reads a scheduler capability refuses a user whose enrolment has lapsed.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use mod_scheduler\local\booking;
use mod_scheduler\local\teacher\overview;
use mod_scheduler\local\teacher\rules;
use mod_scheduler\model\scheduler;
use mod_scheduler\permission\permissions_manager;
use mod_scheduler\permission\scheduler_permissions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The student booking API, the teacher-side rules and the file callback, entered as a user whose course role
 * outlives a suspended or ended enrolment in a course that offers password-less guest access.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(booking::class)]
#[CoversClass(overview::class)]
#[CoversClass(rules::class)]
#[CoversFunction('scheduler_pluginfile_resolve')]
final class permission_every_door_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var \cm_info course module */
    private $cm;
    /** @var \context_module module context */
    private $context;
    /** @var int scheduler id */
    private $schedulerid;
    /** @var int non-editing teacher, owner of the slots */
    private $teacher;
    /** @var int second non-editing teacher */
    private $teacher2;
    /** @var int student who holds a booking */
    private $booked;
    /** @var int student who books in the tests */
    private $student;
    /** @var int control student who books in the tests */
    private $control;
    /** @var int appointment of the booked student */
    private $appid;
    /** @var int the slot that is booked */
    private $bookedslot;
    /** @var int a free slot */
    private $freeslot;

    /**
     * A course with password-less guest access, a scheduler with two slots and files in the student area.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['courseid' => $this->course->id, 'enrol' => 'guest']);
        $DB->set_field('enrol', 'password', '', ['courseid' => $this->course->id, 'enrol' => 'guest']);

        $this->teacher = (int) $gen->create_and_enrol($this->course, 'teacher')->id;
        $this->teacher2 = (int) $gen->create_and_enrol($this->course, 'teacher')->id;
        $this->booked = (int) $gen->create_and_enrol($this->course, 'student')->id;
        $this->student = (int) $gen->create_and_enrol($this->course, 'student')->id;
        $this->control = (int) $gen->create_and_enrol($this->course, 'student')->id;

        $start = time() + DAYSECS;
        $scheduler = $gen->create_module('scheduler', [
            'course' => $this->course->id,
            'usenotes' => 3,
            'usebookingform' => 1,
            'uploadmaxfiles' => 2,
        ], [
            'slottimes' => [$start, $start + HOURSECS],
            'slotteachers' => [$this->teacher, $this->teacher],
            'slotstudents' => [[$this->booked], []],
            'slotexclusivity' => [1, 3],
        ]);
        $this->schedulerid = (int) $scheduler->id;
        $this->cm = get_fast_modinfo($this->course)->get_cm($scheduler->cmid);
        $this->context = \context_module::instance($scheduler->cmid);
        $slots = $DB->get_records('scheduler_slots', ['schedulerid' => $this->schedulerid], 'starttime ASC');
        [$this->bookedslot, $this->freeslot] = array_map('intval', array_keys($slots));
        $this->appid = (int) $DB->get_field('scheduler_appointment', 'id', ['slotid' => $this->bookedslot]);

        get_file_storage()->create_file_from_string([
            'contextid' => $this->context->id,
            'component' => 'mod_scheduler',
            'filearea' => 'studentfiles',
            'itemid' => $this->appid,
            'filepath' => '/',
            'filename' => 'f.txt',
        ], 'content');
    }

    /**
     * The ways an enrolment lapses while its role assignment stays.
     *
     * @return array
     */
    public static function lapse_provider(): array {
        return [
            'suspended' => ['status', ENROL_USER_SUSPENDED],
            'ended' => ['timeend', 1],
        ];
    }

    /**
     * Make one user's enrolment in the course lapse.
     *
     * @param int $userid
     * @param string $field the user_enrolments field to change
     * @param int $value
     */
    private function lapse(int $userid, string $field, int $value): void {
        global $DB;

        $DB->set_field('user_enrolments', $field, $value, ['userid' => $userid]);
        if ($field === 'timeend') {
            $DB->set_field('user_enrolments', 'timestart', 0, ['userid' => $userid]);
        }
    }

    /**
     * Give a capability to an archetype role in the scheduler's context.
     *
     * @param string $capability
     * @param string $archetype role short name
     */
    private function allow(string $capability, string $archetype): void {
        global $DB;

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => $archetype]);
        assign_capability($capability, CAP_ALLOW, $roleid, $this->context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
    }

    /**
     * Number of appointments of the activity.
     *
     * @return int
     */
    private function count_appointments(): int {
        global $DB;

        return $DB->count_records_sql(
            'SELECT COUNT(a.id) FROM {scheduler_appointment} a JOIN {scheduler_slots} s ON s.id = a.slotid
              WHERE s.schedulerid = :sid',
            ['sid' => $this->schedulerid]
        );
    }

    /**
     * A lapsed student, still logged in, books nothing and cancels nothing; the active student does both.
     *
     * @param string $field the user_enrolments field to change
     * @param int $value
     */
    #[DataProvider('lapse_provider')]
    public function test_lapsed_student_cannot_book_or_cancel(string $field, int $value): void {
        $scheduler = scheduler::load_by_id($this->schedulerid);
        $before = $this->count_appointments();

        // Control: an active student books.
        $this->setUser($this->control);
        $this->assertSame('', booking::book($scheduler, $this->freeslot, $this->control, 0));
        $this->assertSame($before + 1, $this->count_appointments());

        $this->lapse($this->student, $field, $value);
        $this->lapse($this->booked, $field, $value);
        $this->assertTrue(has_capability('mod/scheduler:appoint', $this->context, $this->student));

        $this->setUser($this->student);
        try {
            booking::book($scheduler, $this->freeslot, $this->student, 0);
            $this->fail('The booking was accepted');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertSame($before + 1, $this->count_appointments());

        // The lapsed student's own booking stays, whoever asks to cancel it as that student.
        $this->setUser($this->booked);
        try {
            booking::cancel($scheduler, $this->bookedslot, $this->booked, 0);
            $this->fail('The cancellation was accepted');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertSame($before + 1, $this->count_appointments());
    }

    /**
     * The teacher-side routing rules give a lapsed teacher nothing beyond what the capability reads grant.
     *
     * @param string $field the user_enrolments field to change
     * @param int $value
     */
    #[DataProvider('lapse_provider')]
    public function test_lapsed_teacher_is_refused_by_the_teacher_rules(string $field, int $value): void {
        $this->allow('mod/scheduler:canseeotherteachersbooking', 'teacher');
        $this->allow('mod/scheduler:seeoverviewoutsideactivity', 'teacher');
        $scheduler = scheduler::load_by_id($this->schedulerid);

        // Control: the active teacher lists every teacher's appointments and widens the scope.
        $this->setUser($this->teacher2);
        $rules = new rules($scheduler, new scheduler_permissions($this->context, $this->teacher2), $this->teacher2);
        $this->assertSame('allappointments', $rules->resolve_subpage('allappointments'));
        $this->assertSame($this->teacher, overview::resolve_teacherid($this->context, $this->teacher));
        $this->assertSame('site', overview::resolve_scope($this->context, 'site'));

        $this->lapse($this->teacher2, $field, $value);
        $this->assertTrue(has_capability('mod/scheduler:canseeotherteachersbooking', $this->context, $this->teacher2));

        $this->setUser($this->teacher2);
        $rules = new rules($scheduler, new scheduler_permissions($this->context, $this->teacher2), $this->teacher2);
        $this->assertSame('myappointments', $rules->resolve_subpage('allappointments'));
        $this->assertSame(0, overview::resolve_teacherid($this->context, $this->teacher));
        $this->assertSame('activity', overview::resolve_scope($this->context, 'site'));
    }

    /**
     * A student whose enrolment lapsed reads no file of the activity, their own included: the course is closed
     * to them. The active student reads theirs.
     *
     * @param string $field the user_enrolments field to change
     * @param int $value
     */
    #[DataProvider('lapse_provider')]
    public function test_lapsed_student_reads_no_file(string $field, int $value): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/scheduler/lib.php');

        $args = [$this->appid, 'f.txt'];
        $this->setUser($this->booked);
        $this->assertNotNull(scheduler_pluginfile_resolve($this->course, $this->cm, $this->context, 'studentfiles', $args));

        $this->lapse($this->booked, $field, $value);
        $this->assertTrue(has_capability('mod/scheduler:appoint', $this->context, $this->booked));

        $this->setUser($this->booked);
        $this->assertNull(scheduler_pluginfile_resolve($this->course, $this->cm, $this->context, 'studentfiles', $args));
    }

    /**
     * No file of the plugin reads a scheduler capability directly: every read goes through
     * {@see permissions_manager::holds()}, so a lapsed enrolment is never missed at a new door.
     */
    public function test_no_direct_scheduler_capability_read_outside_the_manager(): void {
        global $CFG;

        $root = $CFG->dirroot . '/mod/scheduler';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $offenders = [];
        $checked = 0;
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            $relative = substr($path, strlen($root) + 1);
            if (
                $file->getExtension() !== 'php' || str_starts_with($relative, 'tests/')
                || str_starts_with($relative, 'vendor/') || $relative === 'classes/permission/permissions_manager.php'
            ) {
                continue;
            }
            $checked++;
            $code = file_get_contents($path);
            $pattern = '/\b(?:has_capability|has_any_capability|require_capability)\(\s*\[?\s*\'mod\/scheduler:/';
            if (preg_match_all($pattern, $code, $m)) {
                $offenders[$relative] = count($m[0]);
            }
        }
        $this->assertGreaterThan(40, $checked);
        // The one remaining read asks the role without the admin override, next to holds().
        $this->assertSame(['classes/courseformat/overview.php' => 2], $offenders);
    }
}
