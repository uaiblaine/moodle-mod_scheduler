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
 * A lock factory that grants every lock and records when each one is taken and released.
 *
 * PHPUnit runs one process, so a second booking cannot race the one under test. This factory stands in for
 * the race: a callback runs at the moment a lock is granted (the other process's write that committed just
 * before), and the log shows what the code under test did while it held the lock.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

/**
 * A lock factory that grants every lock, logs it, and runs callbacks when a lock is taken and released.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class booking_spy_lock_factory implements \core\lock\lock_factory {
    /** @var array entries ['get', resource] and ['release', resource], in order */
    public static array $log = [];

    /** @var callable|null run with the resource name when a lock is granted */
    public static $onacquire = null;

    /** @var callable|null run with the resource name when a lock is released, before it is logged */
    public static $onrelease = null;

    /**
     * Forget the log and the callbacks.
     */
    public static function reset(): void {
        self::$log = [];
        self::$onacquire = null;
        self::$onrelease = null;
    }

    /**
     * Nothing to set up.
     *
     * @param string $type The lock type.
     */
    public function __construct($type) {
    }

    /**
     * Waiting is supported.
     *
     * @return bool
     */
    public function supports_timeout() {
        return true;
    }

    /**
     * Locks would be released with the process.
     *
     * @return bool
     */
    public function supports_auto_release() {
        return true;
    }

    /**
     * Always available, so lock_config hands it out.
     *
     * @return bool
     */
    public function is_available() {
        return true;
    }

    /**
     * Grant the lock, log it, then run the acquire callback.
     *
     * @param string $resource The resource.
     * @param int $timeout The wait.
     * @param int $maxlifetime The lifetime.
     * @return \core\lock\lock
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        self::$log[] = ['get', $resource];
        if (self::$onacquire) {
            (self::$onacquire)($resource);
        }

        return new \core\lock\lock($resource, $this);
    }

    /**
     * Run the release callback, then log the release.
     *
     * @param \core\lock\lock $lock The lock.
     * @return bool
     */
    public function release_lock(\core\lock\lock $lock) {
        if (self::$onrelease) {
            (self::$onrelease)($lock->get_key());
        }

        self::$log[] = ['release', $lock->get_key()];
        return true;
    }
}
