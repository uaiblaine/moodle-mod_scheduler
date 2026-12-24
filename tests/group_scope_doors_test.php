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
 * Tests of the group scope of the doors that reach a slot by its id, in separate groups mode.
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
 * A scheduler in separate groups mode: teacher 1 and student A in group A, teacher 2 and student B in group B. The
 * actor is in group A and holds every scheduler capability over other teachers' slots (manageallappointments,
 * canseeotherteachersbooking, editall*, canscheduletootherteachers) but not moodle/site:accessallgroups, which is
 * prohibited: the slot list shows them teacher 1's slots only, and no door may reach teacher 2's slot by its id.
 * The editing teacher holds accessallgroups and reaches both.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(scheduler_permissions::class)]
#[CoversClass(rules::class)]
#[CoversClass(\mod_scheduler\courseformat\overview::class)]
#[CoversFunction('scheduler_teacher_action')]
#[CoversFunction('scheduler_teacher_require_screen')]
#[CoversFunction('scheduler_can_read_file')]
#[CoversFunction('scheduler_export_groups_in_scope')]
final class group_scope_doors_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler in separate groups mode */
    private $scheduler;
    /** @var \stdClass group A */
    private $groupa;
    /** @var \stdClass group B */
    private $groupb;
    /** @var \stdClass non-editing teacher in group A */
    private $teacher1;
    /** @var \stdClass non-editing teacher in group B */
    private $teacher2;
    /** @var \stdClass manager of other teachers' slots in group A, without accessallgroups */
    private $actor;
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
        require_once($CFG->dirroot . '/mod/scheduler/exportlib.php');

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher1 = $gen->create_and_enrol($this->course, 'teacher');
        $this->teacher2 = $gen->create_and_enrol($this->course, 'teacher');
        $this->editor = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->studenta = $gen->create_and_enrol($this->course, 'student');
        $this->studentb = $gen->create_and_enrol($this->course, 'student');

        $system = \context_system::instance()->id;
        $roleid = $gen->create_role(['shortname' => 'scopedmanager']);
        $caps = ['manage', 'attend', 'manageallappointments', 'canseeotherteachersbooking', 'editallgrades',
            'editallattended', 'editallnotes', 'canscheduletootherteachers', 'viewslots'];
        foreach ($caps as $cap) {
            assign_capability('mod/scheduler:' . $cap, CAP_ALLOW, $roleid, $system);
        }
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $system);
        accesslib_clear_all_caches_for_unit_testing();
        $this->actor = $gen->create_and_enrol($this->course, 'scopedmanager');

        $this->groupa = $gen->create_group(['courseid' => $this->course->id]);
        $this->groupb = $gen->create_group(['courseid' => $this->course->id]);
        $memberships = [
            [$this->groupa, $this->teacher1],
            [$this->groupa, $this->studenta],
            [$this->groupa, $this->actor],
            [$this->groupb, $this->teacher2],
            [$this->groupb, $this->studentb],
        ];
        foreach ($memberships as [$group, $user]) {
            $gen->create_group_member(['groupid' => $group->id, 'userid' => $user->id]);
        }

        $instance = $gen->create_module(
            'scheduler',
            ['course' => $this->course->id, 'usenotes' => 3, 'usebookingform' => 1, 'uploadmaxfiles' => 2],
            ['groupmode' => SEPARATEGROUPS]
        );
        $this->scheduler = scheduler::load_by_id($instance->id);

        $context = $this->scheduler->get_context();
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $context, $this->actor));
        $this->assertTrue(has_capability('mod/scheduler:manageallappointments', $context, $this->actor));
        $this->assertTrue(has_capability('moodle/site:accessallgroups', $context, $this->editor));

        $this->setUser($this->actor);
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
        }
        $slot->save();
        return $this->scheduler->get_slot($slot->id);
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
     * Every answer of the permission functions on a slot and its first appointment.
     *
     * @param scheduler_permissions $permissions
     * @param slot $slot
     * @return array function name => bool
     */
    private static function answers(scheduler_permissions $permissions, slot $slot): array {
        $app = array_values($slot->get_appointments())[0];
        return [
            'teacher_can_see_slot' => $permissions->teacher_can_see_slot($slot),
            'can_edit_slot' => $permissions->can_edit_slot($slot),
            'can_see_appointment' => $permissions->can_see_appointment($app),
            'can_edit_grade' => $permissions->can_edit_grade($app),
            'can_edit_attended' => $permissions->can_edit_attended($app),
            'can_edit_notes' => $permissions->can_edit_notes($app),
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
     * A slot's stored field.
     *
     * @param slot $slot
     * @param string $field
     * @return mixed
     */
    private static function field(slot $slot, string $field) {
        global $DB;
        return $DB->get_field('scheduler_slots', $field, ['id' => $slot->id]);
    }

    /**
     * Every permission function refuses the actor the slot of a teacher outside their groups and grants the slot of a
     * teacher of their group; the same actor reaches both once the activity is not in separate groups, and the
     * editing teacher reaches both.
     */
    public function test_permission_functions_follow_the_teacher_scope(): void {
        global $DB;
        $slot1 = $this->make_slot($this->teacher1, [$this->studenta]);
        $slot2 = $this->make_slot($this->teacher2, [$this->studentb]);
        $all = array_fill_keys(array_keys(self::answers($this->permissions($this->actor), $slot1)), true);
        $none = array_fill_keys(array_keys($all), false);

        $this->assertSame($none, self::answers($this->permissions($this->actor), $slot2));
        $this->assertSame($all, self::answers($this->permissions($this->actor), $slot1));
        $this->assertSame($all, self::answers($this->permissions($this->editor), $slot2));
        $this->assertSame([(int) $this->groupa->id], $this->permissions($this->actor)->get_group_restriction());
        $this->assertNull($this->permissions($this->editor)->get_group_restriction());

        // The teacher of the slot keeps their own slot whatever the scope.
        $this->assertTrue($this->permissions($this->teacher2)->can_edit_slot($slot2));

        $DB->set_field('course_modules', 'groupmode', VISIBLEGROUPS, ['id' => $this->scheduler->cmid]);
        $this->assertNull($this->permissions($this->actor)->get_group_restriction());
        $this->assertSame($all, self::answers($this->permissions($this->actor), $slot2));
    }

    /**
     * An actor in no group is bounded to their own slots, as the slot list shows them nothing else.
     */
    public function test_actor_in_no_group_reaches_only_their_own_slots(): void {
        groups_remove_member($this->groupa->id, $this->actor->id);
        $slot1 = $this->make_slot($this->teacher1, [$this->studenta]);
        $own = $this->make_slot($this->actor, [$this->studentb]);

        $permissions = $this->permissions($this->actor);
        $this->assertSame([], $permissions->get_group_restriction());
        $this->assertFalse($permissions->teacher_can_see_slot($slot1));
        $this->assertTrue($permissions->teacher_can_see_slot($own));
        $this->assertTrue($permissions->can_edit_slot($own));
    }

    /**
     * The slot actions of the teacher view refuse the slot of a teacher outside the actor's groups and change
     * nothing; the same actions on a slot of a teacher of the group are accepted.
     */
    public function test_slot_actions_refuse_a_slot_out_of_scope(): void {
        global $DB;
        $slot1 = $this->make_slot($this->teacher1, [$this->studenta]);
        $slot2 = $this->make_slot($this->teacher2, [$this->studentb]);
        $app2 = array_values($slot2->get_appointments())[0];
        $app1 = array_values($slot1->get_appointments())[0];

        $this->assert_refused($this->actor, 'saveseen', ['slotid' => $slot2->id, 'seen' => [$app2->id]]);
        $this->assertSame(0, (int) $DB->get_field('scheduler_appointment', 'attended', ['id' => $app2->id]));
        $this->assert_accepted($this->actor, 'saveseen', ['slotid' => $slot1->id, 'seen' => [$app1->id]]);
        $this->assertSame(1, (int) $DB->get_field('scheduler_appointment', 'attended', ['id' => $app1->id]));

        $DB->set_field('scheduler_slots', 'exclusivity', 1, ['id' => $slot2->id]);
        $DB->set_field('scheduler_slots', 'exclusivity', 1, ['id' => $slot1->id]);
        $this->assert_refused($this->actor, 'allowgroup', ['slotid' => $slot2->id]);
        $this->assertSame(1, (int) self::field($slot2, 'exclusivity'));
        $this->assert_accepted($this->actor, 'allowgroup', ['slotid' => $slot1->id]);
        $this->assertSame(0, (int) self::field($slot1, 'exclusivity'));

        $this->assert_refused($this->actor, 'forbidgroup', ['slotid' => $slot2->id]);
        $this->assertSame(1, (int) self::field($slot2, 'exclusivity'));
        $this->assert_accepted($this->actor, 'forbidgroup', ['slotid' => $slot1->id]);
        $this->assertSame(1, (int) self::field($slot1, 'exclusivity'));

        $this->assert_refused($this->actor, 'revokeall', ['slotid' => $slot2->id]);
        $this->assertSame(1, $DB->count_records('scheduler_appointment', ['slotid' => $slot2->id]));
        $this->assert_accepted($this->actor, 'revokeall', ['slotid' => $slot1->id]);
        $this->assertSame(0, $DB->count_records('scheduler_appointment', ['slotid' => $slot1->id]));

        $this->assert_refused($this->actor, 'deleteslots', ['items' => "{$slot1->id},{$slot2->id}"]);
        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $slot1->id]));
        $this->assert_refused($this->actor, 'deleteslot', ['slotid' => $slot2->id]);
        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $slot2->id]));
        $this->assert_accepted($this->actor, 'deleteslot', ['slotid' => $slot1->id]);
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $slot1->id]));

        // The editing teacher reaches the slot of group B.
        $this->assert_accepted($this->editor, 'deleteslot', ['slotid' => $slot2->id]);
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $slot2->id]));
    }

    /**
     * The slot edit screen refuses the slot of a teacher outside the actor's groups and opens one of their group.
     */
    public function test_updateslot_screen_refuses_a_slot_out_of_scope(): void {
        $slot1 = $this->make_slot($this->teacher1);
        $slot2 = $this->make_slot($this->teacher2);

        $screen = function (slot $slot): \stdClass {
            $_GET = ['slotid' => $slot->id];
            $_POST = [];
            $permissions = $this->permissions($this->actor);
            $rules = new rules($this->scheduler, $permissions, (int) $this->actor->id);
            return \scheduler_teacher_require_screen('updateslot', '', $this->scheduler, $permissions, $rules);
        };
        try {
            $screen($slot2);
            $this->fail('Expected the refusal of the updateslot screen');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertSame((int) $slot1->id, (int) $screen($slot1)->slot->id);
    }

    /**
     * deleteall and deleteallunused delete what the actor's list shows: the slots of teachers of their group, never
     * those of group B; the editing teacher deletes every slot.
     */
    public function test_delete_all_keeps_slots_out_of_scope(): void {
        global $DB;
        $booked1 = $this->make_slot($this->teacher1, [$this->studenta]);
        $empty1 = $this->make_slot($this->teacher1);
        $booked2 = $this->make_slot($this->teacher2, [$this->studentb]);
        $empty2 = $this->make_slot($this->teacher2);

        \core\notification::fetch();
        $this->assert_accepted($this->actor, 'deleteallunused');
        // The slots out of scope are not told about: no "kept" beside the count of slots deleted.
        $this->assertCount(1, \core\notification::fetch());
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $empty1->id]));
        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $empty2->id]));
        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $booked1->id]));

        $this->assert_accepted($this->actor, 'deleteall');
        $this->assertCount(1, \core\notification::fetch());
        $this->assertFalse($DB->record_exists('scheduler_slots', ['id' => $booked1->id]));
        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $booked2->id]));
        $this->assertTrue($DB->record_exists('scheduler_slots', ['id' => $empty2->id]));

        $this->assert_accepted($this->editor, 'deleteall');
        $this->assertSame(0, $DB->count_records('scheduler_slots', ['schedulerid' => $this->scheduler->id]));
    }

    /**
     * The files of a slot and its appointment outside the actor's groups are not served, through the pluginfile
     * callback and the file browser; those of a slot of their group are.
     */
    public function test_files_out_of_scope_are_not_served(): void {
        $slot1 = $this->make_slot($this->teacher1, [$this->studenta]);
        $slot2 = $this->make_slot($this->teacher2, [$this->studentb]);
        $context = $this->scheduler->get_context();
        $cm = get_fast_modinfo($this->course)->get_cm($this->scheduler->cmid);
        $items = [];
        foreach ([1 => $slot1, 2 => $slot2] as $key => $slot) {
            $appid = (int) array_values($slot->get_appointments())[0]->id;
            $items[$key] = ['slotnote' => (int) $slot->id, 'appointmentnote' => $appid, 'teachernote' => $appid,
                'studentfiles' => $appid];
            foreach ($items[$key] as $area => $itemid) {
                get_file_storage()->create_file_from_string([
                    'contextid' => $context->id, 'component' => 'mod_scheduler', 'filearea' => $area,
                    'itemid' => $itemid, 'filepath' => '/', 'filename' => 'f.txt',
                ], 'x');
            }
        }

        // Creating the slots set up the page for output; the callback sets the course of a fresh page.
        $GLOBALS['PAGE'] = new \moodle_page();
        $this->setUser($this->actor);
        foreach ($items[2] as $area => $itemid) {
            $this->assertNull(scheduler_pluginfile_resolve($this->course, $cm, $context, $area, [$itemid, 'f.txt']), $area);
            $this->assertNull(
                get_file_browser()->get_file_info($context, 'mod_scheduler', $area, $itemid, '/', 'f.txt'),
                $area
            );
        }
        foreach ($items[1] as $area => $itemid) {
            $this->assertNotNull(scheduler_pluginfile_resolve($this->course, $cm, $context, $area, [$itemid, 'f.txt']), $area);
        }
    }

    /**
     * The teachers a slot may be given to, offered by the slot form and accepted by its save, and those of the date
     * list's teacher menu, are those of the actor's groups and the actor; the editing teacher gets every teacher.
     */
    public function test_slot_teachers_follow_the_scope(): void {
        global $PAGE;
        $this->setUser($this->actor);
        $rules = rules::for_current_user($this->scheduler);
        $ids = array_map('intval', array_keys($rules->get_assignable_teachers()));
        $this->assertContains((int) $this->teacher1->id, $ids);
        $this->assertContains((int) $this->actor->id, $ids);
        $this->assertNotContains((int) $this->teacher2->id, $ids);
        $menu = array_keys($rules->teachers_in_scope($this->scheduler->get_available_teachers()));
        $this->assertEqualsCanonicalizing($ids, array_map('intval', $menu));

        try {
            $rules->resolve_slot_teacher($this->teacher2->id);
            $this->fail('Expected the invaliduser refusal');
        } catch (\moodle_exception $e) {
            $this->assertSame('invaliduser', $e->errorcode);
        }
        $this->assertSame((int) $this->teacher1->id, $rules->resolve_slot_teacher($this->teacher1->id));

        $url = new \moodle_url('/mod/scheduler/view.php', ['id' => $this->scheduler->cmid]);
        $PAGE->set_url($url);
        $html = (new \scheduler_editslot_form($url, $this->scheduler, $this->scheduler->get_cm(), ''))->render();
        $this->assertSame(1, preg_match('~<select[^>]*name="teacherid".*?</select>~s', $html, $m));
        $this->assertStringContainsString('value="' . $this->teacher1->id . '"', $m[0]);
        $this->assertStringNotContainsString('value="' . $this->teacher2->id . '"', $m[0]);

        $this->setUser($this->editor);
        $assignable = rules::for_current_user($this->scheduler)->get_assignable_teachers();
        $this->assertArrayHasKey($this->teacher2->id, $assignable);
        $this->assertSame(
            (int) $this->teacher2->id,
            rules::for_current_user($this->scheduler)->resolve_slot_teacher($this->teacher2->id)
        );
    }

    /**
     * The date list's teacher menu, as datelist.php prints it, offers the teachers of the actor's groups and not
     * teacher 2; the editing teacher's menu offers teacher 2.
     */
    public function test_date_list_teacher_menu_follows_the_scope(): void {
        $this->make_slot($this->teacher1, [$this->studenta]);
        $this->make_slot($this->teacher2, [$this->studentb]);
        // The page lists the viewer's own bookings; with none it ends in a notice.
        $this->make_slot($this->actor, [$this->studenta]);
        $this->make_slot($this->editor, [$this->studenta]);

        $menu = function (\stdClass $viewer): string {
            $html = $this->datelist($viewer);
            $this->assertSame(1, preg_match('~<select[^>]*name="teacherid".*?</select>~s', $html, $m));
            return $m[0];
        };
        $actormenu = $menu($this->actor);
        $this->assertStringContainsString('value="' . $this->teacher1->id . '"', $actormenu);
        $this->assertStringNotContainsString('value="' . $this->teacher2->id . '"', $actormenu);
        $this->assertStringContainsString('value="' . $this->teacher2->id . '"', $menu($this->editor));

        // An actor in no group has no current group (id 0, which lists every teacher): only the scope can narrow it.
        $loose = $this->getDataGenerator()->create_and_enrol($this->course, 'scopedmanager');
        $this->make_slot($loose, [$this->studenta]);
        $loosemenu = $menu($loose);
        $this->assertStringNotContainsString('value="' . $this->teacher1->id . '"', $loosemenu);
        $this->assertStringNotContainsString('value="' . $this->teacher2->id . '"', $loosemenu);
    }

    /**
     * The date list page as a viewer sees it (view.php includes datelist.php with these variables).
     *
     * @param \stdClass $viewer
     * @return string the HTML of the page
     */
    private function datelist(\stdClass $viewer): string {
        global $CFG, $DB, $OUTPUT, $PAGE, $USER;
        $GLOBALS['PAGE'] = new \moodle_page();
        $PAGE = $GLOBALS['PAGE'];
        $this->setUser($viewer);
        $scheduler = scheduler::load_by_id($this->scheduler->id);
        $cm = $scheduler->get_cm();
        $course = $DB->get_record('course', ['id' => $cm->course]);
        $context = $scheduler->get_context();
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $cm->id]);
        $PAGE->set_context($context);
        $permissions = new scheduler_permissions($context, $USER->id);
        $output = $PAGE->get_renderer('mod_scheduler');
        ob_start();
        include($CFG->dirroot . '/mod/scheduler/datelist.php');
        return ob_get_clean();
    }

    /**
     * The export's group columns and per-teacher pages show only the actor's groups and the teachers in them; the
     * editing teacher's export shows both groups.
     */
    public function test_export_groups_and_teacher_pages_follow_the_scope(): void {
        $this->make_slot($this->teacher1, [$this->studenta]);
        $slot2 = $this->make_slot($this->teacher2, [$this->studentb]);

        $this->setUser($this->actor);
        $multi = new \scheduler_groups_multi_field($this->scheduler);
        $this->assertSame([$this->groupa->name], $multi->get_headers($this->scheduler));
        $single = new \scheduler_groups_single_field();
        $app2 = array_values($slot2->get_appointments())[0];
        $this->assertSame('', $single->get_value($slot2, $app2));

        $canvas = new class extends \scheduler_html_canvas {
            /** @var string[] page titles */
            public $titles = [];

            /**
             * Record the page title.
             *
             * @param string $title
             */
            public function start_page($title) {
                $this->titles[] = $title;
                parent::start_page($title);
            }
        };
        $permissions = $this->permissions($this->actor);
        $data = (object) ['includewhom' => 'all', 'field-studentfullname' => 1, 'paging' => 'perteacher'];
        $request = scheduler_export_request($this->scheduler, $permissions, $data, (int) $this->groupa->id);
        (new \scheduler_export($canvas))->build(
            $this->scheduler,
            $request->fields,
            'onelineperappointment',
            $request->userid,
            $request->groups,
            0,
            true,
            $request->pageperteacher
        );
        $this->assertSame([fullname($this->teacher1)], array_values(array_filter($canvas->titles)));

        $this->setUser($this->editor);
        $multi = new \scheduler_groups_multi_field($this->scheduler);
        $this->assertEqualsCanonicalizing([$this->groupa->name, $this->groupb->name], $multi->get_headers($this->scheduler));
        $single = new \scheduler_groups_single_field();
        $this->assertSame($this->groupb->name, $single->get_value($slot2, $app2));
    }

    /**
     * The course overview counts the students of the actor's groups only; the editing teacher's counts every student.
     */
    public function test_course_overview_counts_follow_the_scope(): void {
        global $PAGE;
        $cm = get_fast_modinfo($this->course)->get_cm($this->scheduler->cmid);
        $count = function () use ($cm, $PAGE): int {
            $overview = new \mod_scheduler\courseformat\overview($cm, new \core\output\renderer_helper());
            return (int) $overview->get_extra_overview_items()['openappointments']->get_value();
        };
        $PAGE->set_url('/course/overview.php', ['id' => $this->course->id]);

        $this->setUser($this->actor);
        $this->assertSame(1, $count());
        $this->setUser($this->editor);
        $this->assertSame(2, $count());
    }

    /**
     * S1: the conflicts a save describes leave out the slots of teachers out of the actor's scope; the editing teacher,
     * who holds accessallgroups, is shown all of them.
     */
    public function test_visible_conflicts_follow_the_scope(): void {
        $inscope = $this->make_slot($this->teacher1);
        $outofscope = $this->make_slot($this->teacher2);
        $start = (int) $inscope->starttime;
        $conflicts = $this->scheduler->get_conflicts($start, $start + 900, 0, 0, SCHEDULER_ALL);
        $this->assertEqualsCanonicalizing([$inscope->id, $outofscope->id], array_keys($conflicts));

        $this->setUser($this->actor);
        $visible = rules::for_current_user($this->scheduler)->visible_conflicts($conflicts, (int) $this->teacher2->id);
        $this->assertSame([(int) $inscope->id], array_map('intval', array_keys($visible)));

        $this->setUser($this->editor);
        $visible = rules::for_current_user($this->scheduler)->visible_conflicts($conflicts, (int) $this->teacher2->id);
        $this->assertEqualsCanonicalizing([$inscope->id, $outofscope->id], array_keys($visible));
    }

    /**
     * S2: a posted teacher out of the actor's scope is read as an unknown teacher (the viewer's own rows).
     */
    public function test_overview_teacher_follows_the_scope(): void {
        $context = $this->scheduler->get_context();
        $this->setUser($this->actor);
        $this->assertSame(0, overview::resolve_teacherid($context, (int) $this->teacher2->id));
        $this->assertSame((int) $this->teacher1->id, overview::resolve_teacherid($context, (int) $this->teacher1->id));

        $this->setUser($this->editor);
        $this->assertSame((int) $this->teacher2->id, overview::resolve_teacherid($context, (int) $this->teacher2->id));
    }

    /**
     * S3: the free slots of other teachers that the statistics count are those of teachers in the viewer's scope.
     */
    public function test_statistics_free_slots_follow_the_scope(): void {
        $this->make_slot($this->teacher1);
        $this->make_slot($this->teacher2);
        $this->make_slot($this->teacher2);

        foreach ([[$this->actor, 1], [$this->editor, 3]] as [$viewer, $expected]) {
            $this->setUser($viewer);
            $stats = new statistics($this->scheduler, $this->permissions($viewer), (int) $viewer->id, null);
            $this->assertSame($expected, $stats->overall([])->freenotowned, fullname($viewer));
        }
    }

    /**
     * S4: every figure of the statistics counts only slots of teachers in the viewer's scope or the viewer's own.
     *
     * Teacher 1 (group A) and teacher 2 (group B) each hold a booked slot, student A in both: the actor, in group A
     * without accessallgroups, gets no teacher 2 anywhere, and student A's total time is teacher 1's slot alone. The
     * editor, and the actor once the activity is in visible groups mode, see teacher 2 as well.
     */
    public function test_statistics_figures_follow_the_teacher_scope(): void {
        global $DB;
        $start = time() + DAYSECS;
        $slot1 = $this->make_slot($this->teacher1, [$this->studenta]);
        $slot2 = $this->make_slot($this->teacher2, [$this->studenta, $this->studentb]);
        $DB->set_field('scheduler_slots', 'starttime', $start, ['id' => $slot1->id]);
        $DB->set_field('scheduler_slots', 'starttime', $start + HOURSECS, ['id' => $slot2->id]);

        $figures = function (\stdClass $viewer): array {
            $this->setUser($viewer);
            $stats = new statistics($this->scheduler, $this->permissions($viewer), (int) $viewer->id, null);
            return [
                'staff' => array_map('intval', array_keys($stats->staff_durations())),
                'starts' => array_map('intval', array_keys($stats->booked_start_times())),
                'students' => array_map('intval', array_keys($stats->student_durations())),
                'studentatime' => (int) ($stats->student_durations()[$this->studenta->id]->totaltime ?? 0),
                'overall' => $stats->overall([
                    $this->studenta->id => $this->studenta,
                    $this->studentb->id => $this->studentb,
                ]),
            ];
        };

        $actor = $figures($this->actor);
        $this->assertSame([(int) $this->teacher1->id], $actor['staff']);
        $this->assertSame([$start], $actor['starts']);
        $this->assertSame([(int) $this->studenta->id], $actor['students']);
        $this->assertSame(15, $actor['studentatime']);
        $this->assertSame(1, $actor['overall']->registered);

        // Controls: the editor reaches every group, and visible groups mode lifts the restriction.
        $editor = $figures($this->editor);
        $this->assertEqualsCanonicalizing(
            [(int) $this->teacher1->id, (int) $this->teacher2->id],
            $editor['staff']
        );
        $this->assertEqualsCanonicalizing([$start, $start + HOURSECS], $editor['starts']);
        $this->assertCount(2, $editor['students']);
        $this->assertSame(30, $editor['studentatime']);
        $this->assertSame(2, $editor['overall']->registered);

        $DB->set_field('course_modules', 'groupmode', VISIBLEGROUPS, ['id' => $this->scheduler->cmid]);
        get_fast_modinfo($this->course->id, 0, true);
        $visible = $figures($this->actor);
        $this->assertEqualsCanonicalizing(
            [(int) $this->teacher1->id, (int) $this->teacher2->id],
            $visible['staff']
        );
        $this->assertSame(30, $visible['studentatime']);
    }
}
