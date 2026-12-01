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

use mod_scheduler\model\scheduler;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Reminders, mail markup, capability risks and the student label.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(task\send_reminders::class)]
#[CoversClass(\scheduler_messenger::class)]
#[CoversClass(local\teacher\session_size::class)]
final class audit_hardening_test extends \advanced_testcase {
    /** @var \stdClass course */
    private $course;
    /** @var \stdClass teacher */
    private $teacher;
    /** @var \stdClass first student */
    private $student1;
    /** @var \stdClass second student */
    private $student2;

    /**
     * Create the course and its users.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Ann & Bob']);
        $this->student1 = $gen->create_and_enrol($this->course, 'student');
        $this->student2 = $gen->create_and_enrol($this->course, 'student');
    }

    /**
     * An activity with one slot due for its reminder, booked by both students.
     *
     * @return scheduler
     */
    private function create_due_slot(): scheduler {
        global $DB;
        $instance = $this->getDataGenerator()->create_module('scheduler', ['course' => $this->course->id], [
            'slottimes' => [time() + HOURSECS],
            'slotteachers' => [$this->teacher->id],
            'slotexclusivity' => [2],
            'slotstudents' => [[$this->student1->id, $this->student2->id]],
        ]);
        $DB->set_field('scheduler_slots', 'emaildate', time() - MINSECS, ['schedulerid' => $instance->id]);
        $DB->set_field('scheduler_slots', 'appointmentlocation', 'Room 1 < 2', ['schedulerid' => $instance->id]);
        return scheduler::load_by_id($instance->id);
    }

    /**
     * Run the reminder task and return the messages it sent.
     *
     * @return array the messages, keyed by position
     */
    private function run_reminders(): array {
        $sink = $this->redirectMessages();
        (new task\send_reminders())->execute();
        $messages = $sink->get_messages();
        $sink->close();
        return $messages;
    }

    /**
     * A student whose enrolment is suspended gets no reminder; the active one does.
     */
    public function test_reminders_skip_a_student_with_a_suspended_enrolment(): void {
        global $DB;
        $this->create_due_slot();
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($instance, $this->student1->id, ENROL_USER_SUSPENDED);

        $recipients = array_map(fn($m) => (int) $m->useridto, $this->run_reminders());

        $this->assertSame([(int) $this->student2->id], array_values($recipients));
    }

    /**
     * Plain-text values are escaped in the HTML body and left as they are in the plain one.
     */
    public function test_mail_values_are_escaped_only_in_the_html_body(): void {
        $this->create_due_slot();

        $messages = $this->run_reminders();
        $this->assertCount(2, $messages);
        $message = reset($messages);

        $this->assertStringContainsString('Ann &amp; Bob', $message->fullmessagehtml);
        $this->assertStringNotContainsString('Ann & Bob', $message->fullmessagehtml);
        $this->assertStringContainsString('Ann & Bob', $message->fullmessage);
        $this->assertStringContainsString('Room 1 < 2', $message->fullmessage);
        $this->assertStringNotContainsString('&amp;', $message->fullmessage);
    }

    /**
     * The role name reaches a mail as plain text and is escaped once, by the HTML body only.
     */
    public function test_staff_role_name_is_escaped_once_in_mail(): void {
        global $DB;
        $scheduler = $this->create_due_slot();
        $DB->set_field('scheduler', 'staffrolename', 'Tutor & Mentor', ['id' => $scheduler->id]);
        $scheduler = scheduler::load_by_id($scheduler->id);

        $vars = \scheduler_messenger::get_scheduler_variables(
            $scheduler,
            null,
            $this->teacher,
            $this->student1,
            $this->course,
            $this->student1
        );
        $this->assertSame('Tutor & Mentor', $vars['STAFFROLE']);
        $html = \scheduler_messenger::compile_mail_template('teachercancelled', 'html', $vars);
        $this->assertStringContainsString('Tutor &amp; Mentor', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $plain = \scheduler_messenger::compile_mail_template('teachercancelled', 'plain', $vars);
        $this->assertStringContainsString('Tutor & Mentor', $plain);
        $this->assertStringNotContainsString('&amp;', $plain);

        // Control: pages that print the name into HTML still get the escaped spelling.
        $this->assertSame('Tutor &amp; Mentor', $scheduler->get_teacher_name());
    }

    /**
     * The slot form's save applies the form's rules itself: a link that is not http(s) is not stored, and an
     * exclusivity of zero is refused.
     */
    public function test_slot_save_cleans_the_link_and_refuses_a_zero_exclusivity(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/scheduler/slotforms.php');
        $scheduler = $this->create_due_slot();
        $slotid = (int) $DB->get_field('scheduler_slots', 'id', ['schedulerid' => $scheduler->id]);
        $slot = $DB->get_record('scheduler_slots', ['id' => $slotid]);
        $this->setUser($this->teacher);
        $form = new \scheduler_editslot_form(
            new \moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]),
            $scheduler,
            $scheduler->get_cm(),
            '',
            ['slotid' => $slotid]
        );
        $editor = fn() => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()];
        $data = (object) [
            'starttime' => $slot->starttime,
            'duration' => $slot->duration,
            'exclusivityenable' => 1,
            'exclusivity' => 0,
            'teacherid' => $slot->teacherid,
            'appointmentlocation' => '',
            'visibility' => $slot->visibility,
            'meetingurl' => 'javascript:alert(1)',
            'hideuntil' => 0,
            'emaildate' => 0,
            'notes_editor' => $editor(),
            'bookinggroupid' => 0,
            'appointment_repeats' => 0,
        ];

        try {
            $form->save_slot($slotid, $data);
            $this->fail('An exclusivity of zero was saved');
        } catch (\moodle_exception $e) {
            $this->assertSame('exclusivitypositive', $e->errorcode);
        }
        $this->assertSame(2, (int) $DB->get_field('scheduler_slots', 'exclusivity', ['id' => $slotid]));

        $data->exclusivity = 3;
        $form->save_slot($slotid, $data);
        $this->assertSame(3, (int) $DB->get_field('scheduler_slots', 'exclusivity', ['id' => $slotid]));
        $this->assertSame('', $DB->get_field('scheduler_slots', 'meetingurl', ['id' => $slotid]));

        // Control: an http(s) link is stored as posted.
        $data->meetingurl = 'https://meet.example.com/room';
        $form->save_slot($slotid, $data);
        $this->assertSame('https://meet.example.com/room', $DB->get_field('scheduler_slots', 'meetingurl', ['id' => $slotid]));
    }

    /**
     * A session with no weekday counts no slot, without walking the range.
     */
    public function test_session_with_no_weekday_counts_nothing(): void {
        $data = (object) [
            'rangestart' => time(), 'rangeend' => time() + 20 * YEARSECS,
            'starthour' => 8, 'startminute' => 0, 'endhour' => 12, 'endminute' => 0,
            'divide' => 1, 'duration' => 15, 'break' => 0,
        ];
        $this->assertSame(0, local\teacher\session_size::count_slots($data));
        $data->monday = 1;
        $this->assertSame(local\teacher\session_size::MAX_SLOTS + 1, local\teacher\session_size::count_slots($data));
    }

    /**
     * Each capability declares the risks of what it lets its holder do.
     */
    public function test_capabilities_declare_their_risks(): void {
        global $CFG;
        $capabilities = [];
        require($CFG->dirroot . '/mod/scheduler/db/access.php');

        $expected = [
            'mod/scheduler:addinstance' => RISK_XSS,
            'mod/scheduler:appoint' => RISK_SPAM,
            'mod/scheduler:attend' => RISK_PERSONAL,
            'mod/scheduler:manage' => RISK_PERSONAL | RISK_SPAM | RISK_DATALOSS,
            'mod/scheduler:manageallappointments' => RISK_PERSONAL | RISK_DATALOSS,
            'mod/scheduler:canscheduletootherteachers' => RISK_SPAM,
            'mod/scheduler:canseeotherteachersbooking' => RISK_PERSONAL,
            'mod/scheduler:seeoverviewoutsideactivity' => RISK_PERSONAL,
            'mod/scheduler:editallattended' => RISK_DATALOSS,
            'mod/scheduler:editallgrades' => RISK_DATALOSS,
            'mod/scheduler:editallnotes' => RISK_DATALOSS,
            'mod/scheduler:disengage' => 0,
            'mod/scheduler:viewslots' => 0,
            'mod/scheduler:viewfullslots' => 0,
            'mod/scheduler:seeotherstudentsbooking' => RISK_PERSONAL,
            'mod/scheduler:seeotherstudentsresults' => RISK_PERSONAL,
        ];
        $actual = array_map(fn($def) => $def['riskbitmask'] ?? 0, $capabilities);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    /**
     * The student label prints its extra fields as text.
     */
    public function test_student_label_escapes_its_extra_fields(): void {
        global $OUTPUT;
        $html = $OUTPUT->render_from_template('mod_scheduler/studentid', [
            'fullname' => 'Alpha One',
            'extrafields' => [['name' => 'email', 'value' => '<b>a@example.com</b>']],
        ]);
        $this->assertStringContainsString('&lt;b&gt;a@example.com&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }
}
