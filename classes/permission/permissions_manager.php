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
 * Base class for permission checks.
 *
 * @package    mod_scheduler
 * @copyright  2019 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler\permission;

/**
 * The base class for permission checks of one user in one context.
 *
 * Capability results are cached for the lifetime of the instance. Every capability is read through
 * {@see holds()}, so a role left behind by a lapsed enrolment grants nothing.
 *
 * @copyright  2019 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class permissions_manager
{
    /** @var int */
    protected $userid;
    /** @var \context */
    protected $context;
    /** @var string */
    protected $prefix;
    /** @var array */
    protected $caps;

    /**
     * permissions_manager constructor.
     *
     * @param string $pluginname frankenstyle name whose capabilities are checked, e.g. 'mod_scheduler'
     * @param \context $context
     * @param int $userid
     */
    protected function __construct($pluginname, \context $context, $userid) {

        $this->userid = $userid;
        $this->context = $context;
        $this->prefix = str_replace('_', '/', $pluginname) . ':';

        $this->caps = [];
    }

    /**
     * Whether the user holds a capability of the plugin in the context.
     *
     * @param string $cap capability name without the plugin prefix, e.g. 'attend'
     * @return bool
     */
    protected function has_capability($cap) {
        if (key_exists($cap, $this->caps)) {
            return $this->caps[$cap];
        } else {
            $fullname = $this->prefix . $cap;
            $hasit = self::holds($fullname, $this->context, (int) $this->userid);
            $this->caps[$cap] = $hasit;
            return $hasit;
        }
    }

    /**
     * Whether a user holds a capability in a scheduler's context and may use it there.
     *
     * The one capability read of the plugin: every can_* of the permission classes reaches it through
     * {@see has_capability()}, and a page or service that asks a scheduler capability outside those classes
     * asks it here. A role assignment outlives the suspension or the end of the enrolment that gave it (core
     * never unassigns on suspend), and require_login() lets such a user in as a temporary guest where the
     * course offers guest access without a password, so has_capability() alone would hand them the powers of
     * the role their enrolment left behind. A course-level grant counts only while the user's enrolment in
     * the course is not {@see enrolment_lapsed()}; a grant at the system level counts whatever the
     * enrolment says, except while the current user has switched role in the course.
     *
     * @param string $capability Full capability name, e.g. 'mod/scheduler:appoint'.
     * @param \context $context The scheduler context (or any context inside a course).
     * @param int $userid The user.
     * @return bool
     */
    public static function holds(string $capability, \context $context, int $userid): bool {
        global $USER;

        if (!has_capability($capability, $context, $userid)) {
            return false;
        }
        $coursecontext = $context->get_course_context(false);
        if (!$coursecontext || !self::enrolment_lapsed($coursecontext, $userid)) {
            return true;
        }
        if ($userid === (int) $USER->id && is_role_switched((int) $coursecontext->instanceid)) {
            return false;
        }

        return has_capability($capability, \context_system::instance(), $userid);
    }

    /**
     * Whether the user {@see holds()} at least one of the capabilities.
     *
     * @param string[] $capabilities Full capability names.
     * @param \context $context The scheduler context.
     * @param int $userid The user.
     * @return bool
     */
    public static function holds_any(array $capabilities, \context $context, int $userid): bool {
        foreach ($capabilities as $capability) {
            if (self::holds($capability, $context, $userid)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Throw unless the user {@see holds()} the capability.
     *
     * @param string $capability Full capability name.
     * @param \context $context The scheduler context.
     * @param int $userid The user.
     * @throws \required_capability_exception
     */
    public static function require_holds(string $capability, \context $context, int $userid): void {
        if (!self::holds($capability, $context, $userid)) {
            throw new \required_capability_exception($context, $capability, 'nopermissions', '');
        }
    }

    /**
     * Whether a user is enrolled in the course in a way that grants no access, and does not otherwise view it.
     *
     * Core's own distinction, as require_login($course) draws it: is_enrolled(..., false) finds any enrolment
     * (suspended, ended, or on a disabled method included), is_enrolled(..., true) only an active one, and
     * is_viewing() (moodle/course:view) admits a user without an enrolment. A user enrolled nowhere in the
     * course (a category or system role) has no enrolment to have lapsed.
     *
     * @param \context_course $context The course.
     * @param int $userid The user.
     * @return bool True when the user's enrolment lapsed and they do not view the course otherwise.
     */
    public static function enrolment_lapsed(\context_course $context, int $userid): bool {
        return !is_viewing($context, $userid)
            && is_enrolled($context, $userid, '', false)
            && !is_enrolled($context, $userid, '', true);
    }

    /**
     * Whether the user holds at least one of the given capabilities.
     *
     * @param array $caps capability names without the plugin prefix
     * @return bool
     */
    protected function has_any_capability(array $caps) {
        foreach ($caps as $cap) {
            if ($this->has_capability($cap)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The context the capabilities are checked in.
     *
     * @return \context
     */
    public function get_context() {
        return $this->context;
    }

    /**
     * Throw a nopermissions exception unless the condition holds.
     *
     * @param mixed $condition
     * @throws \moodle_exception
     */
    public function ensure($condition) {
        if (!$condition) {
            throw new \moodle_exception('nopermissions');
        }
    }
}
