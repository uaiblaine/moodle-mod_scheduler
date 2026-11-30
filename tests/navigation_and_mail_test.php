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

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The settings navigation and the mail language, both read globals.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('scheduler_extend_settings_navigation')]
#[CoversClass(\scheduler_messenger::class)]
final class navigation_and_mail_test extends \advanced_testcase {
    /**
     * The teacher's activity navigation carries the statistics and export entries; a student's does not.
     *
     * @return void
     */
    public function test_settings_navigation_follows_the_teacher_capabilities(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'teacher');
        $student = $gen->create_and_enrol($course, 'student');
        $scheduler = $gen->create_module('scheduler', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('scheduler', $scheduler->id);

        $keys = function (\stdClass $user) use ($course, $cm): array {
            global $CFG;
            require_once($CFG->dirroot . '/mod/scheduler/lib.php');
            $this->setUser($user);
            $page = new \moodle_page();
            $page->set_cm($cm, $course);
            $page->set_context(\context_module::instance($cm->id));
            $page->set_url(new \moodle_url('/mod/scheduler/view.php', ['id' => $cm->id]));
            $node = \navigation_node::create('scheduler', null, \navigation_node::TYPE_SETTING, null, 'modulesettings');
            scheduler_extend_settings_navigation(new \settings_navigation($page), $node);
            return $node->get_children_key_list();
        };

        $this->assertContains('schedulerstatistics', $keys($teacher));
        $this->assertNotContains('schedulerstatistics', $keys($student));
    }

    /**
     * With neither a course nor a user language, mail goes out in the site language.
     *
     * @return void
     */
    public function test_message_language_falls_back_to_the_site_language(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->lang = 'xx';
        $method = new \ReflectionMethod(\scheduler_messenger::class, 'get_message_language');
        $user = (object) ['lang' => ''];
        $course = (object) ['id' => SITEID, 'lang' => ''];
        $this->assertSame('xx', $method->invoke(null, $user, $course));
        $user->lang = 'pt_br';
        $this->assertSame('pt_br', $method->invoke(null, $user, $course));
    }
}
