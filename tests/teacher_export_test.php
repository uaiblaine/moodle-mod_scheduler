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
 * Tests of the export: identity columns, HTML escaping and multi-column fields.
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

/**
 * Tests of exportlib.php.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('scheduler_get_export_fields')]
#[CoversClass(\scheduler_html_canvas::class)]
#[CoversClass(\scheduler_export::class)]
final class teacher_export_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler */
    private $scheduler;
    /** @var \stdClass non-editing teacher */
    private $teacher;

    /**
     * Load exportlib.php and create a course with a scheduler.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/exportlib.php');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'teacher');
        $instance = $gen->create_module('scheduler', ['course' => $this->course->id]);
        $this->scheduler = scheduler::load_by_id($instance->id);
    }

    /**
     * Ids of the export fields offered to the current user.
     *
     * @return string[]
     */
    private function available_ids(): array {
        $ids = [];
        foreach (scheduler_get_export_fields($this->scheduler) as $field) {
            if ($field->is_available($this->scheduler)) {
                $ids[] = $field->get_id();
            }
        }
        return $ids;
    }

    /**
     * An HTML canvas whose current page can be read.
     *
     * @return \scheduler_html_canvas
     */
    private static function inspectable_canvas(): \scheduler_html_canvas {
        return new class extends \scheduler_html_canvas {
            /**
             * The cells and mergers of the current page.
             *
             * @return \stdClass
             */
            public function page(): \stdClass {
                return $this->curpage;
            }
        };
    }

    /**
     * Identity columns follow the site's identity fields and moodle/site:viewuseridentity.
     */
    public function test_identity_fields(): void {
        global $DB;
        $this->setUser($this->teacher);

        set_config('showuseridentity', 'email');
        $ids = $this->available_ids();
        $this->assertContains('studentemail', $ids);
        $this->assertNotContains('studentusername', $ids);
        $this->assertNotContains('studentidnumber', $ids);
        $this->assertContains('studentfullname', $ids);

        set_config('showuseridentity', 'email,username,idnumber');
        $ids = $this->available_ids();
        $this->assertContains('studentusername', $ids);
        $this->assertContains('studentidnumber', $ids);

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('moodle/site:viewuseridentity', CAP_PROHIBIT, $roleid, $this->scheduler->get_context()->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $ids = $this->available_ids();
        $this->assertNotContains('studentemail', $ids);
        $this->assertNotContains('studentusername', $ids);
        $this->assertNotContains('studentidnumber', $ids);
    }

    /**
     * Two custom profile fields of the same type get distinct export ids.
     */
    public function test_profile_field_ids_are_unique(): void {
        $gen = $this->getDataGenerator();
        $gen->create_custom_profile_field(['datatype' => 'text', 'shortname' => 'one', 'name' => 'One']);
        $gen->create_custom_profile_field(['datatype' => 'text', 'shortname' => 'two', 'name' => 'Two']);
        $ids = array_map(fn($f) => $f->get_id(), scheduler_get_export_fields($this->scheduler));
        $this->assertSame(count($ids), count(array_unique($ids)));
    }

    /**
     * The HTML canvas escapes cell text and titles.
     */
    public function test_html_canvas_escapes(): void {
        $canvas = new \scheduler_html_canvas();
        $canvas->set_title('<i>Title</i>');
        $canvas->start_page('<script>page</script>');
        $canvas->write_string(0, 0, '<b>x</b>', $canvas->formatheader);
        $canvas->write_string(1, 0, '<img src=x onerror=alert(1)>', $canvas->formatbold);
        $html = $canvas->as_html(0, true);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<i>Title', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringContainsString('&lt;script&gt;page', $html);
    }

    /**
     * Group fields: no warning outside the activity's grouping, one value per column for an empty slot, and the
     * "(multiple)" row and the summary span every column of a multi-column field.
     */
    public function test_group_fields_and_multiple_rows(): void {
        $gen = $this->getDataGenerator();
        $student = $gen->create_and_enrol($this->course, 'student');
        $student2 = $gen->create_and_enrol($this->course, 'student');
        $g1 = $gen->create_group(['courseid' => $this->course->id]);
        $g2 = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $student->id]);
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $g2->id]);

        $instance = $gen->create_module('scheduler', ['course' => $this->course->id], ['groupingid' => $grouping->id]);
        $grouped = scheduler::load_by_id($instance->id);

        $slot = new slot($grouped);
        $slot->teacherid = $this->teacher->id;
        $slot->starttime = time() + DAYSECS;
        $slot->duration = 15;
        $slot->exclusivity = 0;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $grouped->visibility;
        foreach ([$student, $student2] as $user) {
            $slot->create_appointment()->studentid = $user->id;
        }
        $slot->save();
        $slot = $grouped->get_slot($slot->id);
        $app = $slot->get_appointments()[0];

        $single = new \scheduler_groups_single_field();
        $this->assertSame('', $single->get_value($slot, $app));

        $multi = new \scheduler_groups_multi_field($this->scheduler);
        $this->assertSame(['', ''], $multi->get_values($slot, null));

        $fields = [new \scheduler_location_field(), $multi, new \scheduler_student_field('studentfullname', 'fullname', 25)];
        foreach ($fields as $field) {
            $field->set_renderer($GLOBALS['PAGE']->get_renderer('mod_scheduler'));
        }

        $canvas = self::inspectable_canvas();
        $export = new \scheduler_export($canvas);
        $export->build($grouped, [new \scheduler_location_field(), $multi, $fields[2]], 'onelineperslot', 0, 0, 0, true, false);
        $page = $canvas->page();
        $headercols = count($page->cells[0]);
        $this->assertSame(4, $headercols);
        $this->assertCount($headercols, $page->cells[1]);
        $this->assertSame(get_string('multiple', 'scheduler'), $page->cells[1][3]);

        $canvas = self::inspectable_canvas();
        $export = new \scheduler_export($canvas);
        $columns = [new \scheduler_location_field(), $multi, $fields[2]];
        $export->build($grouped, $columns, 'appointmentsgrouped', 0, 0, 0, true, false);
        $this->assertSame(3, $canvas->page()->mergers[1][0]);
    }

    /**
     * The single group column of a student in no group of the activity's grouping is empty, without a PHP warning;
     * a student of a group in the grouping gets its name.
     */
    public function test_groups_single_field_outside_the_grouping(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $outside = $gen->create_and_enrol($this->course, 'student');
        $inside = $gen->create_and_enrol($this->course, 'student');
        $other = $gen->create_group(['courseid' => $this->course->id]);
        $ingroup = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Grouped']);
        $gen->create_group_member(['groupid' => $other->id, 'userid' => $outside->id]);
        $gen->create_group_member(['groupid' => $ingroup->id, 'userid' => $inside->id]);
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $ingroup->id]);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->scheduler->cmid]);
        rebuild_course_cache((int) $this->course->id, true);
        $scheduler = scheduler::load_by_id((int) $this->scheduler->id);
        $this->assertSame((int) $grouping->id, (int) $scheduler->get_cm()->groupingid);

        $slot = new slot($scheduler);
        $slot->teacherid = $this->teacher->id;
        $slot->starttime = time() + DAYSECS;
        $slot->duration = 15;
        $slot->exclusivity = 0;
        $slot->hideuntil = 0;
        $slot->appointmentlocation = '';
        $slot->visibility = $scheduler->visibility;
        foreach ([$outside, $inside] as $user) {
            $slot->create_appointment()->studentid = $user->id;
        }
        $slot->save();
        $slot = $scheduler->get_slot($slot->id);
        $field = new \scheduler_groups_single_field();

        // A warning is the only sign of a missing default here: it fails this test, not only the run.
        set_error_handler(function (int $errno, string $errstr): bool {
            throw new \ErrorException($errstr, 0, $errno);
        }, E_WARNING);
        try {
            $this->assertSame('', $field->get_value($slot, $slot->get_student_appointment($outside->id)));
            $this->assertSame('Grouped', $field->get_value($slot, $slot->get_student_appointment($inside->id)));
        } finally {
            restore_error_handler();
        }
    }
}
