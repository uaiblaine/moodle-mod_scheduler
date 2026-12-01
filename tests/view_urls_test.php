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

namespace mod_scheduler;

use PHPUnit\Framework\Attributes\CoversNothing;
use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\permission\scheduler_permissions;

/**
 * What the two list pages print: group names escaped, and no session key in navigation links.
 *
 * The pages are rendered the way view.php includes them, as a non-editing teacher and as a student.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class view_urls_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var scheduler scheduler */
    private $scheduler;
    /** @var \stdClass non-editing teacher */
    private $teacher;
    /** @var \stdClass student */
    private $student;
    /** @var \stdClass group */
    private $group;
    /** @var \moodle_url|null the URL the page set for returning to the view after an action */
    private $viewurl;

    /**
     * Course, a group whose stored name holds markup (as a restore can leave it), and a scheduler with 26 slots.
     */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        require_once($CFG->dirroot . '/mod/scheduler/renderable.php');

        set_config('groupscheduling', 1, 'mod_scheduler');
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'teacher');
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $this->group = $gen->create_group(['courseid' => $this->course->id, 'name' => 'plain']);
        $DB->set_field('groups', 'name', 'A & B <x>', ['id' => $this->group->id]);
        $gen->create_group_member(['groupid' => $this->group->id, 'userid' => $this->teacher->id]);
        $gen->create_group_member(['groupid' => $this->group->id, 'userid' => $this->student->id]);
        $instance = $gen->create_module('scheduler', [
            'course' => $this->course->id,
            'bookingrouping' => 0,
        ], ['groupmode' => SEPARATEGROUPS]);
        $this->scheduler = scheduler::load_by_id($instance->id);
        $booker = $gen->create_and_enrol($this->course, 'student');
        $gen->create_group_member(['groupid' => $this->group->id, 'userid' => $booker->id]);
        for ($i = 0; $i < 27; $i++) {
            $slot = new slot($this->scheduler);
            $slot->teacherid = $this->teacher->id;
            $slot->starttime = time() + DAYSECS + $i * 3600;
            $slot->duration = 30;
            $slot->exclusivity = 1;
            $slot->hideuntil = 0;
            $slot->appointmentlocation = '';
            $slot->visibility = $this->scheduler->visibility;
            if ($i === 0) {
                // One booking of another student, so that the teacher's list shows the attendance form.
                $slot->create_appointment()->studentid = $booker->id;
            }
            $slot->save();
        }
    }

    /**
     * Render a list page as a user, the way view.php includes it.
     *
     * @param \stdClass $user
     * @param string $script teacherview.php or studentview.php
     * @return string
     */
    private function render_page(\stdClass $user, string $script): string {
        global $CFG, $DB, $PAGE, $USER, $COURSE;
        $this->setUser($user);
        $scheduler = scheduler::load_by_id($this->scheduler->id);
        $cm = $scheduler->get_cm();
        $course = $DB->get_record('course', ['id' => $cm->course]);
        $COURSE = $course;
        $context = $scheduler->get_context();
        $permissions = new scheduler_permissions($context, $USER->id);
        $PAGE->set_url('/mod/scheduler/view.php', ['id' => $cm->id]);
        $PAGE->set_context($context);
        $output = $PAGE->get_renderer('mod_scheduler');
        $action = 'view';
        $subaction = '';
        $offset = 0;
        $subpage = 'myappointments';
        $_GET['appointgroup'] = (string) $this->group->id;
        ob_start();
        include($CFG->dirroot . '/mod/scheduler/' . $script);
        $this->viewurl = $viewurl ?? null;
        return ob_get_clean();
    }

    /**
     * M4: the student's group menu prints the name escaped.
     */
    public function test_student_view_escapes_group_names(): void {
        $html = $this->render_page($this->student, 'studentview.php');
        $this->assertStringContainsString('A &amp; B', $html);
        $this->assertStringNotContainsString('A & B', $html);
        $this->assertStringNotContainsString('<x>', $html);
    }

    /**
     * The links of the page that only show another page of the list carry no session key.
     *
     * @param string $html
     */
    private function assert_paging_links_without_sesskey(string $html): void {
        preg_match_all('/<a href="([^"]*offset=\d[^"]*)"[^>]*class="page-link"/', $html, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $href) {
            $this->assertStringNotContainsString('sesskey', $href);
        }
    }

    /**
     * M4 and M7 on the teacher view (one render: the script declares a function, so it is included once per process):
     * the group name is escaped; paging and screen-opening links hold no session key; the delete link does.
     */
    public function test_teacher_view_escapes_names_and_keeps_keys_out_of_navigation(): void {
        $html = $this->render_page($this->teacher, 'teacherview.php');
        $this->assertStringContainsString('A &amp; B', $html);
        $this->assertStringNotContainsString('A & B', $html);
        $this->assertStringNotContainsString('<x>', $html);
        // The "your groups" message lists the teacher's own groups, escaped; the raw name appears nowhere in it.
        $this->assertSame(1, preg_match('~<div class="groupmodeyourgroups">(.*?)</div>~s', $html, $message));
        $this->assertStringContainsString('Only students in A &amp; B ', $message[1]);
        $this->assertStringNotContainsString('A & B', $message[1]);
        $this->assertStringNotContainsString('<x>', $message[1]);
        $this->assert_paging_links_without_sesskey($html);
        preg_match_all('/href="([^"]*what=(?:addsession|addslot|updateslot)[^"]*)"/', $html, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $href) {
            $this->assertStringNotContainsString('sesskey', $href);
        }
        // Post/Redirect/Get: every action ends in a redirect (teacher_actions_test::assert_accepted) to this URL.
        $this->assertNotNull($this->viewurl);
        $this->assertNull($this->viewurl->get_param('sesskey'));
        $this->assertSame('view', $this->viewurl->get_param('what'));
        // The destructive links open the confirmation page: no key, no client-side confirm.
        preg_match_all('/href="([^"]*what=(?:deleteslot|deleteslots|deleteunused|deleteonlymine)[^"]*)"/', $html, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $href) {
            $this->assertStringNotContainsString('sesskey', $href);
        }
        // Control: a link that performs an action at once still carries the key.
        $this->assertMatchesRegularExpression('/href="[^"]*what=(?:allowgroup|forbidgroup)[^"]*sesskey=/', $html);
        // The attendance form posts its key in a hidden field, not in its address.
        $pattern = '~<form action="([^"]*what=saveseen[^"]*)"[^>]*class="studentselectform">(.*?)</form>~s';
        $this->assertSame(1, preg_match($pattern, $html, $form));
        $this->assertStringNotContainsString('sesskey', $form[1]);
        $this->assertStringContainsString('name="sesskey" value="' . sesskey() . '"', $form[2]);
    }

    /**
     * M7: the student's paging bar and group menu hold no session key; the booking link does.
     */
    public function test_student_view_navigation_has_no_sesskey(): void {
        $html = $this->render_page($this->student, 'studentview.php');
        $this->assert_paging_links_without_sesskey($html);
        preg_match('/<form[^>]*id="appointgroupform".*?<\/form>/s', $html, $form);
        $this->assertNotEmpty($form);
        $this->assertStringNotContainsString('sesskey', $form[0]);
        // Control: the button that performs an action still carries the key.
        $this->assertMatchesRegularExpression('/name="sesskey"/', $html);
    }
}
