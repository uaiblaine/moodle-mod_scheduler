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
 * Capability results are cached for the lifetime of the instance.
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
            $hasit = has_capability($fullname, $this->context, $this->userid);
            $this->caps[$cap] = $hasit;
            return $hasit;
        }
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
