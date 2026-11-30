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
 * A scheduler model whose purge of one chosen slot fails.
 *
 * Core heals the broken records a real failure would need (contexts are recreated on demand, observer
 * exceptions are caught), so the failure is injected at the seam the purge calls for each slot.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

/**
 * A scheduler model whose purge of the slot named in {@see $failingslotid} throws.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lifecycle_failing_purge_scheduler extends \mod_scheduler\model\scheduler {
    /** @var int the slot whose purge throws */
    public static int $failingslotid = 0;

    /**
     * Throw for the failing slot, purge the others as the model does.
     *
     * @param \mod_scheduler\model\scheduler $scheduler
     * @param int $slotid
     * @throws \moodle_exception for the failing slot
     */
    protected static function purge_unused_slot(\mod_scheduler\model\scheduler $scheduler, int $slotid): void {
        if ($slotid === self::$failingslotid) {
            throw new \moodle_exception('error');
        }

        parent::purge_unused_slot($scheduler, $slotid);
    }
}
