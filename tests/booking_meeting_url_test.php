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
 * Tests of the meeting link rule: one function decides, at the form, the restore, the upgrade and every link.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

use mod_scheduler\local\meeting_url;
use mod_scheduler\model\scheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/scheduler/lib.php');
require_once($CFG->dirroot . '/mod/scheduler/slotforms.php');

/**
 * Tests of {@see meeting_url}, entered through the slot form's validation, the upgrade cleanup and the renderer.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(meeting_url::class)]
final class booking_meeting_url_test extends \advanced_testcase {
    /**
     * Links the rule refuses, and the controls it keeps.
     *
     * @return array [link, expected clean value]
     */
    public static function url_provider(): array {
        return [
            'javascript' => ['javascript:alert(1)', ''],
            'javascript, mixed case' => ['JavaScript:alert(1)', ''],
            'data' => ['data:text/html,<script>alert(1)</script>', ''],
            'relative' => ['/mod/scheduler/view.php?id=1', ''],
            'protocol-relative' => ['//evil.example.com/x', ''],
            'ftp' => ['ftp://files.example.com/x', ''],
            'no host' => ['https://', ''],
            'quote breaks out' => ['https://meet.example.com/"onmouseover="alert(1)', ''],
            'too long' => ['https://meet.example.com/' . str_repeat('a', 2048), ''],
            'empty' => ['', ''],
            'https control' => ['https://meet.example.com/room?id=1', 'https://meet.example.com/room?id=1'],
            'http control' => ['http://meet.example.com/room', 'http://meet.example.com/room'],
            'trimmed control' => ['  https://meet.example.com/room ', 'https://meet.example.com/room'],
        ];
    }

    /**
     * The rule keeps absolute http(s) links whole and turns everything else into ''.
     *
     * @param string $url
     * @param string $expected
     */
    #[DataProvider('url_provider')]
    public function test_clean(string $url, string $expected): void {
        $this->assertSame($expected, meeting_url::clean($url));
    }

    /**
     * The slot form refuses every link the rule refuses, and accepts the controls.
     *
     * @param string $url
     * @param string $expected
     */
    #[DataProvider('url_provider')]
    public function test_slot_form_validation_follows_the_rule(string $url, string $expected): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $rec = $this->getDataGenerator()->create_module('scheduler', ['course' => $course->id]);
        $scheduler = scheduler::load_by_id((int) $rec->id);
        $form = new class (new \moodle_url('/'), $scheduler, $scheduler->get_cm(), []) extends \scheduler_slotform_base {
            /**
             * No fields: only the validation is under test.
             */
            protected function definition() {
            }
        };

        // The form's field is PARAM_RAW_TRIMMED.
        $errors = $form->validation(['meetingurl' => trim($url)], []);

        if ($expected === '' && trim($url) !== '') {
            $this->assertArrayHasKey('meetingurl', $errors);
        } else {
            $this->assertArrayNotHasKey('meetingurl', $errors);
        }
    }

    /**
     * The upgrade cleanup empties stored links the rule refuses and keeps valid ones.
     */
    public function test_stored_invalid_links_are_emptied(): void {
        global $DB;

        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $rec = $gen->create_module('scheduler', ['course' => $course->id], [
            'slottimes' => [time() + DAYSECS, time() + 2 * DAYSECS, time() + 3 * DAYSECS],
            'slotteachers' => [$teacher->id, $teacher->id, $teacher->id],
        ]);
        $ids = array_map('intval', array_keys($DB->get_records('scheduler_slots', ['schedulerid' => $rec->id], 'id')));
        $DB->set_field('scheduler_slots', 'meetingurl', 'javascript:alert(1)', ['id' => $ids[0]]);
        $DB->set_field('scheduler_slots', 'meetingurl', 'https://meet.example.com/ok', ['id' => $ids[1]]);
        $DB->set_field('scheduler_slots', 'meetingurl', ' https://meet.example.com/padded ', ['id' => $ids[2]]);

        $this->assertSame(2, meeting_url::clean_stored());

        $this->assertSame('', (string) $DB->get_field('scheduler_slots', 'meetingurl', ['id' => $ids[0]]));
        $this->assertSame('https://meet.example.com/ok', $DB->get_field('scheduler_slots', 'meetingurl', ['id' => $ids[1]]));
        $this->assertSame('https://meet.example.com/padded', $DB->get_field('scheduler_slots', 'meetingurl', ['id' => $ids[2]]));
    }

    /**
     * A stored link the rule refuses never becomes a link on the appointment page; a valid one does.
     */
    public function test_renderer_links_only_valid_meeting_urls(): void {
        global $DB, $PAGE;

        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $rec = $gen->create_module('scheduler', ['course' => $course->id], [
            'slottimes' => [time() + DAYSECS],
            'slotteachers' => [$teacher->id],
        ]);
        $scheduler = scheduler::load_by_id((int) $rec->id);
        $slotid = (int) $DB->get_field('scheduler_slots', 'id', ['schedulerid' => $rec->id], MUST_EXIST);
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $rec->cmid]);
        $PAGE->set_context($scheduler->get_context());
        $renderer = $PAGE->get_renderer('mod_scheduler');

        $DB->set_field('scheduler_slots', 'meetingurl', 'javascript:alert(1)', ['id' => $slotid]);
        $html = $renderer->render(\scheduler_appointment_info::make_from_slot($scheduler->get_slot($slotid), false, false));
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $html);
        $this->assertStringNotContainsString(get_string('joinmeeting', 'scheduler'), $html);

        // Control: a valid link is shown.
        $DB->set_field('scheduler_slots', 'meetingurl', 'https://meet.example.com/room', ['id' => $slotid]);
        $html = $renderer->render(\scheduler_appointment_info::make_from_slot($scheduler->get_slot($slotid), false, false));
        $this->assertStringContainsString('href="https://meet.example.com/room"', $html);
    }

    /**
     * Every link the renderer builds from a meeting link goes through the rule.
     */
    public function test_every_meeting_link_sink_uses_the_rule(): void {
        global $CFG;

        $source = file_get_contents($CFG->dirroot . '/mod/scheduler/renderer.php');

        $this->assertSame(0, preg_match_all('~moodle_url\(\s*\$[^)]*->meetingurl~', $source));
        $this->assertGreaterThanOrEqual(4, preg_match_all('~meeting_url::clean\(~', $source));
    }
}
