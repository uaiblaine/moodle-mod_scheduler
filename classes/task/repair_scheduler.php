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

namespace mod_scheduler\task;

/**
 * Repairs the gradebook grades, the calendar events and the groups of one activity, queued by the upgrade.
 *
 * Safe to run again on any node: it computes everything from the activity's own rows ({@see \mod_scheduler\local\repair}).
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class repair_scheduler extends \core\task\adhoc_task {
    /**
     * Return the task's name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('repairscheduler', 'mod_scheduler');
    }

    /**
     * Repair the activity named in the task's data.
     */
    public function execute() {
        global $CFG;

        require_once($CFG->dirroot . '/mod/scheduler/lib.php');

        \mod_scheduler\local\repair::repair_scheduler((int) $this->get_custom_data()->schedulerid);
    }
}
