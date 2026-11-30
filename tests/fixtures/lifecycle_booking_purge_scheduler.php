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
 * A scheduler model in whose purge a student books one chosen slot between the selection and the deletion.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler;

/**
 * A scheduler model whose purge books {@see $studentid} into the slot {@see $bookedslotid} just before deleting it,
 * as a booking from another request landing after the purge selected its unused slots.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lifecycle_booking_purge_scheduler extends \mod_scheduler\model\scheduler {
    /** @var int the slot booked during the purge */
    public static int $bookedslotid = 0;

    /** @var int the student who books it */
    public static int $studentid = 0;

    /**
     * Book the chosen slot, then purge as the model does.
     *
     * @param \mod_scheduler\model\scheduler $scheduler
     * @param int $slotid
     */
    protected static function purge_unused_slot(\mod_scheduler\model\scheduler $scheduler, int $slotid): void {
        global $DB;

        if ($slotid === self::$bookedslotid) {
            $DB->insert_record('scheduler_appointment', (object) [
                'slotid' => $slotid,
                'studentid' => self::$studentid,
                'attended' => 0,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }

        parent::purge_unused_slot($scheduler, $slotid);
    }
}
