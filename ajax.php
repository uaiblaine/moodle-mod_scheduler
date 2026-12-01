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
 * AJAX endpoint of the teacher's slot table: saves the "seen" (attended) flag of one appointment.
 *
 * Called by the mod_scheduler/saveseen AMD module.
 *
 * @package    mod_scheduler
 * @copyright  2014 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

use mod_scheduler\model\scheduler;
use mod_scheduler\permission\scheduler_permissions;

require_once(dirname(dirname(dirname(__FILE__))) . '/config.php');
require_once('locallib.php');

$id = required_param('id', PARAM_INT);
$action = required_param('action', PARAM_ALPHA);

$cm = get_coursemodule_from_id('scheduler', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$scheduler = scheduler::load_by_coursemodule_id($id);

require_login($course, true, $cm);
require_sesskey();

$permissions = new scheduler_permissions($scheduler->context, $USER->id);

$return = 'OK';

switch ($action) {
    case 'saveseen':
        $appid = required_param('appointmentid', PARAM_INT);
        $newseen = required_param('seen', PARAM_BOOL);

        // Under the booking lock, so a student's cancellation or edit decides on the flag this writes or not at all.
        \mod_scheduler\local\booking::with_lock($scheduler, function () use ($scheduler, $permissions, $appid, $newseen) {
            // The slot is loaded with this scheduler's id (MUST_EXIST), so an appointment of another activity is refused.
            [$slot, $app] = $scheduler->get_slot_appointment($appid);
            // An appointment out of the user's scope, which no list shows them, is answered as an unknown id.
            if (!$permissions->appointment_in_scope($app)) {
                throw new dml_missing_record_exception('scheduler_slots');
            }
            $permissions->ensure($permissions->can_edit_attended($app));

            $app->attended = $newseen;
            $slot->save();
        });

        break;
}

echo json_encode($return);
die;
