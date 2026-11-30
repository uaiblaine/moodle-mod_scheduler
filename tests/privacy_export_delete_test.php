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
 * Tests of what the privacy provider exports for a teacher and a student, and what its deletions remove.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use mod_scheduler\model\scheduler;
use mod_scheduler\privacy\provider;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Export rows per role, the approved-context filter, and deletion through the model.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
final class privacy_export_delete_test extends provider_testcase {
    /** @var \stdClass The non-editing teacher of every slot. */
    private \stdClass $teacher;

    /** @var \stdClass Student A, booked in slot 1 of the first scheduler and in the second scheduler. */
    private \stdClass $studenta;

    /** @var \stdClass Student B, booked in slot 1 of the first scheduler. */
    private \stdClass $studentb;

    /** @var \context_module The first scheduler, the one approved in the tests. */
    private \context_module $context1;

    /** @var \context_module The second scheduler, never approved. */
    private \context_module $context2;

    /** @var int Slot 1 of the first scheduler, booked by A and B. */
    private int $slot1;

    /** @var int Slot 2 of the first scheduler, unbooked. */
    private int $slot2;

    /** @var int Slot of the second scheduler, booked by A. */
    private int $slot3;

    /** @var int[] Appointment ids keyed 'a1', 'b1', 'a3'. */
    private array $apps;

    /**
     * Two schedulers in one course, a non-editing teacher's slots, two students with notes and files.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();

        $dg = $this->getDataGenerator();
        $course = $dg->create_course();
        $this->teacher = $dg->create_user();
        $this->studenta = $dg->create_user();
        $this->studentb = $dg->create_user();
        $dg->enrol_user($this->teacher->id, $course->id, 'teacher');
        $dg->enrol_user($this->studenta->id, $course->id, 'student');
        $dg->enrol_user($this->studentb->id, $course->id, 'student');

        $s1 = $dg->create_module('scheduler', ['course' => $course->id, 'scale' => 10], [
            'slottimes' => [time() + DAYSECS, time() + 2 * DAYSECS],
            'slotteachers' => [$this->teacher->id, $this->teacher->id],
            'slotstudents' => [[$this->studenta->id, $this->studentb->id]],
        ]);
        $s2 = $dg->create_module('scheduler', ['course' => $course->id, 'scale' => 10], [
            'slottimes' => [time() + 3 * DAYSECS],
            'slotteachers' => [$this->teacher->id],
            'slotstudents' => [[$this->studenta->id]],
        ]);
        $this->context1 = \context_module::instance((int) $s1->cmid);
        $this->context2 = \context_module::instance((int) $s2->cmid);

        [$this->slot1, $this->slot2] = array_map(
            'intval',
            array_keys($DB->get_records('scheduler_slots', ['schedulerid' => $s1->id], 'starttime ASC'))
        );
        $this->slot3 = (int) $DB->get_field('scheduler_slots', 'id', ['schedulerid' => $s2->id], MUST_EXIST);
        $DB->set_field('scheduler_slots', 'meetingurl', 'https://meet.example.com/room1', ['id' => $this->slot1]);
        $DB->set_field('scheduler_slots', 'meetingurl', 'https://meet.example.com/room2', ['id' => $this->slot2]);

        $this->apps = [
            'a1' => $this->appid($this->slot1, $this->studenta),
            'b1' => $this->appid($this->slot1, $this->studentb),
            'a3' => $this->appid($this->slot3, $this->studenta),
        ];
        foreach ($this->apps as $key => $appid) {
            $DB->update_record('scheduler_appointment', (object) [
                'id' => $appid,
                'grade' => 7,
                'appointmentnote' => "Shared note {$key}",
                'teachernote' => "Teacher note {$key}",
                'studentnote' => "Student note {$key}",
            ]);
            $this->add_file($key === 'a3' ? $this->context2 : $this->context1, 'studentfiles', $appid, "upload-{$key}.txt");
            $this->add_file($key === 'a3' ? $this->context2 : $this->context1, 'teachernote', $appid, "tnote-{$key}.txt");
        }

        // Saving through the model writes the calendar events, as the interface does.
        foreach ([$s1, $s2] as $rec) {
            $scheduler = scheduler::load_by_id((int) $rec->id);
            foreach ($scheduler->get_all_slots() as $slot) {
                $slot->save();
            }
        }
    }

    /**
     * The id of one student's appointment in a slot.
     *
     * @param int $slotid The slot.
     * @param \stdClass $student The student.
     * @return int The appointment id.
     */
    private function appid(int $slotid, \stdClass $student): int {
        global $DB;

        return (int) $DB->get_field(
            'scheduler_appointment',
            'id',
            ['slotid' => $slotid, 'studentid' => $student->id],
            MUST_EXIST
        );
    }

    /**
     * Store one file in a scheduler file area.
     *
     * @param \context $context The scheduler context.
     * @param string $area The file area.
     * @param int $itemid The item id.
     * @param string $name The file name.
     */
    private function add_file(\context $context, string $area, int $itemid, string $name): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_scheduler',
            'filearea' => $area,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $name,
        ], 'content of ' . $name);
    }

    /**
     * Count the files (directories excluded) of one area item.
     *
     * @param \context $context The context.
     * @param string $area The file area.
     * @param int $itemid The item id.
     * @return int The number of files.
     */
    private function count_files(\context $context, string $area, int $itemid): int {
        return count(get_file_storage()->get_area_files($context->id, 'mod_scheduler', $area, $itemid, 'id', false));
    }

    /**
     * Count the scheduler's calendar events of one user.
     *
     * @param \stdClass $user The user.
     * @return int The number of events.
     */
    private function count_events(\stdClass $user): int {
        global $DB;

        return $DB->count_records('event', ['modulename' => 'scheduler', 'userid' => $user->id]);
    }

    /**
     * Export the user's data in the first scheduler only.
     *
     * @param \stdClass $user The user.
     */
    private function export_first(\stdClass $user): void {
        provider::export_user_data(new approved_contextlist($user, 'mod_scheduler', [$this->context1->id]));
    }

    /**
     * The teacher's export carries their slots, booked or not, and what they wrote, not the students' own notes or files.
     */
    public function test_teacher_export_carries_own_slots_and_writing_only(): void {
        $this->export_first($this->teacher);
        $w = writer::with_context($this->context1);

        $slot1 = $w->get_data(['slot ' . $this->slot1]);
        $slot2 = $w->get_data(['slot ' . $this->slot2]);
        $this->assertNotEmpty($slot1);
        $this->assertNotEmpty($slot2, 'An unbooked slot of the teacher is exported.');
        $this->assertEquals('https://meet.example.com/room2', $slot2->meetingurl);

        foreach (['a1', 'b1'] as $key) {
            $app = $w->get_data(['slot ' . $this->slot1, 'appointment ' . $this->apps[$key]]);
            $this->assertNotEmpty($app, "Appointment {$key} in the teacher's slot is exported.");
            $this->assertStringContainsString("Teacher note {$key}", $app->teachernote);
            $this->assertStringContainsString("Shared note {$key}", $app->appointmentnote);
            $this->assertObjectNotHasProperty('studentnote', $app);
            $this->assertEmpty(
                $w->get_files(['slot ' . $this->slot1, 'appointment ' . $this->apps[$key]])['upload-' . $key . '.txt'] ?? null,
                'A student upload is not part of the teacher\'s export.'
            );
            $this->assertNotEmpty(
                $w->get_files(['slot ' . $this->slot1, 'appointment ' . $this->apps[$key]])['tnote-' . $key . '.txt'] ?? null
            );
        }

        $this->assertFalse(writer::with_context($this->context2)->has_any_data(), 'An activity outside the approved list.');
    }

    /**
     * S4: a scale level is exported as plain text, as the grade export does; a numeric grade is unchanged.
     */
    public function test_export_writes_the_scale_level_as_plain_text(): void {
        $dg = $this->getDataGenerator();
        $course = $dg->create_course();
        $dg->enrol_user($this->studenta->id, $course->id, 'student');
        $dg->enrol_user($this->teacher->id, $course->id, 'teacher');
        $scale = $dg->create_scale(['courseid' => $course->id, 'scale' => 'Poor,A & B,<b>Top</b>']);
        $instance = $dg->create_module('scheduler', ['course' => $course->id, 'grade' => -$scale->id], [
            'slottimes' => [time() + DAYSECS],
            'slotteachers' => [$this->teacher->id],
            'slotstudents' => [[$this->studenta->id]],
        ]);
        global $DB;
        $slotid = (int) $DB->get_field('scheduler_slots', 'id', ['schedulerid' => $instance->id], MUST_EXIST);
        $appid = $this->appid($slotid, $this->studenta);
        $context = \context_module::instance((int) $instance->cmid);
        $DB->set_field('scheduler_appointment', 'grade', 2, ['id' => $appid]);

        provider::export_user_data(new approved_contextlist($this->studenta, 'mod_scheduler', [$context->id]));
        $app = writer::with_context($context)->get_data(['slot ' . $slotid, 'appointment ' . $appid]);
        $this->assertSame('A & B', $app->grade);

        // Control: another level of the same scale, and the markup-free text of a level with tags.
        writer::reset();
        $DB->set_field('scheduler_appointment', 'grade', 3, ['id' => $appid]);
        provider::export_user_data(new approved_contextlist($this->studenta, 'mod_scheduler', [$context->id]));
        $app = writer::with_context($context)->get_data(['slot ' . $slotid, 'appointment ' . $appid]);
        $this->assertSame('Top', $app->grade);
    }

    /**
     * The student's export carries their appointments, notes and files, and nothing of the other student
     * or of an activity outside the approved list.
     */
    public function test_student_export_carries_own_appointment_only(): void {
        set_config('revealteachernotes', 0, 'mod_scheduler');
        $this->export_first($this->studenta);
        $w = writer::with_context($this->context1);

        $mine = $w->get_data(['slot ' . $this->slot1, 'appointment ' . $this->apps['a1']]);
        $this->assertNotEmpty($mine);
        $this->assertStringContainsString('Student note a1', $mine->studentnote);
        $this->assertObjectNotHasProperty('teachernote', $mine);
        $files = $w->get_files(['slot ' . $this->slot1, 'appointment ' . $this->apps['a1']]);
        $this->assertArrayHasKey('upload-a1.txt', $files);
        $this->assertArrayNotHasKey('tnote-a1.txt', $files);

        $this->assertEmpty($w->get_data(['slot ' . $this->slot1, 'appointment ' . $this->apps['b1']]));
        $this->assertEmpty($w->get_data(['slot ' . $this->slot2]), 'A slot the student did not book.');

        $this->assertFalse(
            writer::with_context($this->context2)->has_any_data(),
            'The student\'s appointment in an activity outside the approved list stays out of the export.'
        );
    }

    /**
     * The metadata names every personal field the export writes, each with an existing string.
     */
    public function test_metadata_names_meetingurl(): void {
        $collection = provider::get_metadata(new collection('mod_scheduler'));
        $fields = [];
        foreach ($collection->get_collection() as $item) {
            if ($item instanceof \core_privacy\local\metadata\types\database_table) {
                foreach ($item->get_privacy_fields() as $field => $stringid) {
                    $fields[$item->get_name() . '.' . $field] = $stringid;
                }
            }
        }

        $this->assertArrayHasKey('scheduler_slots.meetingurl', $fields);
        foreach ($fields as $stringid) {
            $this->assertTrue(get_string_manager()->string_exists($stringid, 'mod_scheduler'), $stringid);
        }
    }

    /**
     * Deleting the student's data, reached through the finder, removes their appointments, files and calendar
     * events in every activity, and leaves the other student's.
     */
    public function test_delete_for_user_through_the_finder(): void {
        global $DB;

        $this->assertGreaterThan(0, $this->count_events($this->studenta));
        $contextids = provider::get_contexts_for_userid((int) $this->studenta->id)->get_contextids();
        $this->assertEqualsCanonicalizing([$this->context1->id, $this->context2->id], $contextids);

        provider::delete_data_for_user(new approved_contextlist($this->studenta, 'mod_scheduler', $contextids));

        $this->assertFalse($DB->record_exists('scheduler_appointment', ['studentid' => $this->studenta->id]));
        $this->assertEquals(0, $this->count_events($this->studenta));
        $this->assertEquals(0, $this->count_files($this->context1, 'studentfiles', $this->apps['a1']));
        $this->assertEquals(0, $this->count_files($this->context2, 'studentfiles', $this->apps['a3']));
        $this->assertEquals(0, $this->count_files($this->context1, 'teachernote', $this->apps['a1']));

        // Control: student B keeps everything.
        $this->assertTrue($DB->record_exists('scheduler_appointment', ['id' => $this->apps['b1']]));
        $this->assertEquals(1, $this->count_events($this->studentb));
        $this->assertEquals(1, $this->count_files($this->context1, 'studentfiles', $this->apps['b1']));
    }

    /**
     * Deleting through the userlist finder removes the approved student's appointment, files and event only.
     */
    public function test_delete_for_users_through_the_finder(): void {
        global $DB;

        $userlist = new userlist($this->context1, 'mod_scheduler');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing(
            [(int) $this->teacher->id, (int) $this->studenta->id, (int) $this->studentb->id],
            array_map('intval', $userlist->get_userids())
        );

        provider::delete_data_for_users(new approved_userlist($this->context1, 'mod_scheduler', [$this->studenta->id]));

        $this->assertFalse($DB->record_exists('scheduler_appointment', ['id' => $this->apps['a1']]));
        $this->assertEquals(0, $this->count_files($this->context1, 'studentfiles', $this->apps['a1']));
        $this->assertFalse($DB->record_exists('event', [
            'modulename' => 'scheduler',
            'userid' => $this->studenta->id,
            'eventtype' => 'SSstu:' . $this->slot1,
        ]));

        // Control: A's appointment in the other activity, and B's here, stay.
        $this->assertTrue($DB->record_exists('scheduler_appointment', ['id' => $this->apps['a3']]));
        $this->assertTrue($DB->record_exists('scheduler_appointment', ['id' => $this->apps['b1']]));
        $this->assertEquals(1, $this->count_events($this->studentb));
    }

    /**
     * Deleting everybody's data in one activity removes its appointments, files and events, not the other's.
     */
    public function test_delete_for_all_users_in_context(): void {
        global $DB;

        provider::delete_data_for_all_users_in_context($this->context1);

        $this->assertFalse($DB->record_exists('scheduler_appointment', ['id' => $this->apps['a1']]));
        $this->assertFalse($DB->record_exists('scheduler_appointment', ['id' => $this->apps['b1']]));
        $this->assertEquals(0, $this->count_files($this->context1, 'studentfiles', $this->apps['b1']));
        $this->assertEquals(0, $this->count_events($this->studentb));

        // Control: the other activity is untouched.
        $this->assertTrue($DB->record_exists('scheduler_appointment', ['id' => $this->apps['a3']]));
        $this->assertEquals(1, $this->count_files($this->context2, 'studentfiles', $this->apps['a3']));
        $this->assertEquals(1, $this->count_events($this->studenta));
    }
}
