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
 * Defines the mod_scheduler booking removed event.
 *
 * @package    mod_scheduler
 * @copyright  2014 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler\event;

/**
 * The mod_scheduler booking removed event.
 *
 * Indicates that a student has removed their booking from a slot.
 *
 * @package    mod_scheduler
 * @copyright  2014 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class booking_removed extends slot_base
{
    /**
     * Create this event on a given slot.
     *
     * @param \mod_scheduler\model\slot $slot
     * @param \stdClass|null $appointment Cancelled appointment data. Its studentid and bookinggroupid go to 'other', from
     *        which {@see \mod_scheduler\observer::booking_removed()} removes the student from the generated course group.
     * @return \core\event\base
     */
    public static function create_from_slot(
        \mod_scheduler\model\slot $slot,
        ?\stdClass $appointment = null
    ) {
        $data = self::base_data($slot);

        if ($appointment !== null) {
            $data['other'] = [
                'studentid' => (int) $appointment->studentid,
                'bookinggroupid' => (int) $appointment->bookinggroupid,
            ];
        }
        $event = self::create($data);
        $event->set_slot($slot);
        return $event;
    }

    /**
     * Init method.
     */
    protected function init() {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    }

    /**
     * Returns localised general event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_bookingremoved', 'scheduler');
    }

    /**
     * Returns non-localised event description with id's for admin use only.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' has removed their booking from the slot with id  '{$this->objectid}'"
                . " in the scheduler with course module id '$this->contextinstanceid'.";
    }
}
