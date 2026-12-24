<?PHP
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
 * Library (public API) of the scheduler module
 *
 * @package    mod_scheduler
 * @copyright  2011 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_scheduler\model\scheduler;

// Library of functions and constants for module Scheduler.

require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
require_once($CFG->dirroot . '/mod/scheduler/mailtemplatelib.php');
require_once($CFG->dirroot . '/mod/scheduler/renderer.php');
require_once($CFG->dirroot . '/mod/scheduler/renderable.php');

define('SCHEDULER_TIMEUNKNOWN', 0);  // This is used for appointments for which no time is entered.
define('SCHEDULER_SELF', 0); // Used for setting conflict search scope.
define('SCHEDULER_OTHERS', 1); // Used for setting conflict search scope.
define('SCHEDULER_ALL', 2); // Used for setting conflict search scope.

define('SCHEDULER_MEAN_GRADE', 0); // Used for grading strategy.
define('SCHEDULER_MAX_GRADE', 1);  // Used for grading strategy.

// Used for scheduler slot member visibility.
define('SCHEDULER_VISIBILITY_ALL', 0);
define('SCHEDULER_VISIBILITY_ANONYMOUS', 1);
define('SCHEDULER_VISIBILITY_SLOT', 2);

/**
 * Given an object containing all the necessary data,
 * will create a new instance and return the id number
 * of the new instance.
 *
 * @param stdClass $data the current instance
 * @param mod_scheduler_mod_form $mform the form that the user filled
 * @return int the new instance id
 * @uses $DB
 */
function scheduler_add_instance($data, $mform = null) {
    global $DB;

    $cmid = $data->coursemodule;

    $data->timemodified = time();
    $data->scale = isset($data->grade) ? $data->grade : 0;

    $data->id = $DB->insert_record('scheduler', $data);

    $DB->set_field('course_modules', 'instance', $data->id, ['id' => $cmid]);
    $context = context_module::instance($cmid);

    if ($mform) {
        $mform->save_mod_data($data, $context);
    }

    scheduler_grade_item_update($data);

    if (class_exists('\core_completion\api')) {
        $completiontimeexpected = !empty($data->completionexpected) ? $data->completionexpected : null;
        \core_completion\api::update_completion_date_event($data->coursemodule, 'scheduler', $data->id, $completiontimeexpected);
    }

    return $data->id;
}

/**
 * Given an object containing all the necessary data,
 * (defined by the form in mod_form.php) this function
 * will update an existing instance with new data.
 *
 * @param stdClass $data
 * @param mod_scheduler_mod_form $mform the form that the user filled
 * @return bool true
 * @uses $DB
 */
function scheduler_update_instance($data, $mform) {
    global $DB;

    $data->timemodified = time();
    $data->id = $data->instance;

    $data->scale = $data->grade;

    $DB->update_record('scheduler', $data);

    $context = context_module::instance($data->coursemodule);
    $mform->save_mod_data($data, $context);

    // Update grade item and grades.
    scheduler_update_grades($data);

    if (class_exists('\core_completion\api')) {
        $completiontimeexpected = !empty($data->completionexpected) ? $data->completionexpected : null;
        \core_completion\api::update_completion_date_event($data->coursemodule, 'scheduler', $data->id, $completiontimeexpected);
    }

    return true;
}


/**
 * Given an ID of an instance of this module,
 * this function will permanently delete the instance
 * and any data that depends on it.
 *
 * @param int $id the instance to be deleted
 * @return bool true if success, false otherwise
 * @uses $DB
 */
function scheduler_delete_instance($id) {
    global $DB;

    if (! $DB->record_exists('scheduler', ['id' => $id])) {
        return false;
    }

    if (get_coursemodule_from_instance('scheduler', $id)) {
        $scheduler = scheduler::load_by_id($id);
        $scheduler->delete();
    } else {
        // Without a course module, as core passes one when it deletes a course, the model cannot be loaded: the rows go.
        scheduler_grade_item_delete($DB->get_record('scheduler', ['id' => $id], '*', MUST_EXIST));
        $DB->delete_records_select(
            'scheduler_appointment',
            'slotid IN (SELECT id FROM {scheduler_slots} WHERE schedulerid = ?)',
            [$id]
        );
        $DB->delete_records('scheduler_slots', ['schedulerid' => $id]);
        $DB->delete_records('scheduler', ['id' => $id]);
    }

    // Clean up any possibly remaining event records.
    $params = ['modulename' => 'scheduler', 'instance' => $id];
    $DB->delete_records('event', $params);

    return true;
}

/**
 * Return a small object with summary information about what a
 * user has done with a given particular instance of this module
 * Used for user activity reports.
 *
 * Only $return->info is set: the numbers of attended and upcoming appointments, and the grade.
 *
 * @param object $course the course instance
 * @param object $user the concerned user instance
 * @param object $mod the current course module instance
 * @param object $scheduler the activity module behind the course module instance
 * @return object an information object as defined above
 */
function scheduler_user_outline($course, $user, $mod, $scheduler) {
    global $USER;

    $scheduler = scheduler::load_by_coursemodule_id($mod->id);
    $upcoming = count($scheduler->get_upcoming_slots_for_student($user->id));
    $attended = count($scheduler->get_attended_slots_for_student($user->id));

    $text = '';

    if ($attended + $upcoming > 0) {
        $a = ['attended' => $attended, 'upcoming' => $upcoming];
        $text .= get_string('outlineappointments', 'scheduler', $a);
    }

    if ($scheduler->can_view_grade_of((int) $user->id, (int) $USER->id)) {
        $grade = $scheduler->get_gradebook_info($user->id);
        if ($grade) {
            $text .= get_string('outlinegrade', 'scheduler', $grade->str_long_grade);
        }
    }

    $return = new stdClass();
    $return->info = $text;
    return $return;
}

/**
 * Prints a detailed representation of what a user has done with
 * a given particular instance of this module, for user activity reports.
 *
 * @param object $course the course instance
 * @param object $user the concerned user instance
 * @param object $mod the current course module instance
 * @param object $scheduler the activity module behind the course module instance
 */
function scheduler_user_complete($course, $user, $mod, $scheduler) {

    global $PAGE, $USER;

    $scheduler = scheduler::load_by_coursemodule_id($mod->id);
    $output = $PAGE->get_renderer('mod_scheduler', null, RENDERER_TARGET_GENERAL);
    // The report may be the student's own (report_outline): a grade the gradebook hides from them is not shown.
    $showgrades = $scheduler->can_view_grade_of((int) $user->id, (int) $USER->id);

    $appointments = $scheduler->get_appointments_for_student($user->id);

    if (count($appointments) > 0) {
        $table = new scheduler_slot_table($scheduler, $showgrades);
        $table->showattended = true;
        foreach ($appointments as $app) {
            $table->add_slot($app->get_slot(), $app, null, false);
        }

        echo $output->render($table);
    } else {
        echo get_string('noappointments', 'scheduler');
    }

    if ($showgrades) {
        $grade = $scheduler->get_gradebook_info($user->id);
        if ($grade) {
            $info = new scheduler_totalgrade_info($scheduler, $grade);
            echo $output->render($info);
        }
    }
}

/**
 * Recent activity callback: the scheduler reports none and prints nothing.
 *
 * @param object $course the course instance
 * @param bool $isteacher true tells a teacher uses the function
 * @param int $timestart a time start timestamp
 * @return bool always false (nothing printed)
 */
function scheduler_print_recent_activity($course, $isteacher, $timestart) {

    return false;
}


/**
 * This function returns whether a scale is being used by a scheduler.
 *
 * @param int $cmid ID of an instance of this module (scheduler.id, not a course module id)
 * @param int $scaleid the id of the scale in question
 * @return bool
 * @uses $DB
 **/
function scheduler_scale_used($cmid, $scaleid) {
    global $DB;

    $return = false;

    // A scale is stored as its negated id in scheduler.scale; a positive value is a maximum point grade.
    $rec = $DB->get_record('scheduler', ['id' => $cmid, 'scale' => -$scaleid]);

    if (!empty($rec) && !empty($scaleid)) {
        $return = true;
    }

    return $return;
}


/**
 * Checks if scale is being used by any instance of scheduler
 *
 * @param int $scaleid the id of the scale in question
 * @return bool True if the scale is used by any scheduler
 * @uses $DB
 */
function scheduler_scale_used_anywhere($scaleid) {
    global $DB;

    if ($scaleid && $DB->record_exists('scheduler', ['scale' => -$scaleid])) {
        return true;
    } else {
        return false;
    }
}


/*
 * Course resetting API
 *
 */

/**
 * Called by course/reset.php
 *
 * @param MoodleQuickForm $mform form passed by reference
 * @uses $COURSE
 * @uses $DB
 */
function scheduler_reset_course_form_definition(&$mform) {
    global $COURSE, $DB;

    $mform->addElement('header', 'schedulerheader', get_string('modulenameplural', 'scheduler'));

    if ($DB->record_exists('scheduler', ['course' => $COURSE->id])) {
        $mform->addElement('checkbox', 'reset_scheduler_slots', get_string('resetslots', 'scheduler'));
        $mform->addElement('checkbox', 'reset_scheduler_appointments', get_string('resetappointments', 'scheduler'));
        $mform->disabledIf('reset_scheduler_appointments', 'reset_scheduler_slots', 'checked');
    }
}

/**
 * Default values for the reset form
 *
 * @param stdClass $course the course in which the reset takes place
 * @return array default values keyed by form element name
 */
function scheduler_reset_course_form_defaults($course) {
    return ['reset_scheduler_slots' => 1, 'reset_scheduler_appointments' => 1];
}


/**
 * Course reset callback, called by reset_course_userdata().
 *
 * In every scheduler of the course, deletes all slots with their appointments when 'reset_scheduler_slots'
 * is set, or else only the appointments when 'reset_scheduler_appointments' is set. When the course start date moves,
 * the booking period of every scheduler moves with it; slots that are kept stay at their dates, since the students
 * booked them there.
 *
 * @param object $data the reset options
 * @return array status entries for the reset report, one per scheduler reset and one for the dates
 */
function scheduler_reset_userdata($data) {
    global $CFG, $DB;

    $status = [];
    $componentstr = get_string('modulenameplural', 'scheduler');

    $success = true;

    if (!empty($data->reset_scheduler_appointments) || !empty($data->reset_scheduler_slots)) {
        $schedulers = $DB->get_records('scheduler', ['course' => $data->courseid]);

        foreach ($schedulers as $srec) {
            $scheduler = scheduler::load_by_id($srec->id);

            // Appointments are removed under the booking lock, as a teacher's removal is.
            \mod_scheduler\local\booking::with_lock($scheduler, function () use ($scheduler, $data) {
                if (!empty($data->reset_scheduler_slots)) {
                    $scheduler->delete_all_slots();
                } else if (!empty($data->reset_scheduler_appointments)) {
                    foreach ($scheduler->get_all_slots() as $slot) {
                        $slot->delete_all_appointments();
                    }
                }
            });

            if (!empty($data->reset_scheduler_slots)) {
                $status[] = ['component' => $componentstr, 'item' => get_string('resetslots', 'scheduler'), 'error' => false];
            } else if (!empty($data->reset_scheduler_appointments)) {
                $status[] = [
                    'component' => $componentstr,
                    'item' => get_string('resetappointments', 'scheduler'),
                    'error' => !$success,
                ];
            }
        }
    }

    // Any date added here is also one the restore step rolls forward.
    if (!empty($data->timeshift)) {
        shift_course_mod_dates('scheduler', ['bookingstart', 'bookingend'], $data->timeshift, $data->courseid);
        $status[] = ['component' => $componentstr, 'item' => get_string('date'), 'error' => false];
    }

    return $status;
}

/**
 * Determine whether a certain feature is supported by Scheduler.
 *
 * @param string $feature FEATURE_xx constant for requested feature
 * @return mixed True if module supports feature, null if doesn't know
 */
function scheduler_supports($feature) {
    switch ($feature) {
        case FEATURE_GROUPS:
            return true;
        case FEATURE_GROUPINGS:
            return true;
        case FEATURE_MOD_INTRO:
            return true;
        case FEATURE_COMPLETION_TRACKS_VIEWS:
            return false;
        case FEATURE_GRADE_HAS_GRADE:
            return true;
        case FEATURE_GRADE_OUTCOMES:
            return false;
        case FEATURE_BACKUP_MOODLE2:
            return true;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_ADMINISTRATION;
        default:
            return null;
    }
}

/* Gradebook API */

/**
 * Update the gradebook from the appointment grades; with grading off (scale 0) the grade item is deleted.
 *
 * @param object $schedulerrecord scheduler record
 * @param int $userid specific user only, 0 means all
 * @param bool $nullifnone not used
 * @uses $CFG
 * @uses $DB
 */
function scheduler_update_grades($schedulerrecord, $userid = 0, $nullifnone = true) {
    global $CFG, $DB;
    require_once($CFG->libdir . '/gradelib.php');

    $scheduler = scheduler::load_by_id($schedulerrecord->id);

    if ($scheduler->scale == 0) {
        scheduler_grade_item_update($schedulerrecord);
    } else if ($grades = $scheduler->get_user_grades($userid)) {
        foreach ($grades as $k => $v) {
            if ($v->rawgrade == -1) {
                $grades[$k]->rawgrade = null;
            }
        }

        scheduler_grade_item_update($schedulerrecord, $grades);
    } else {
        scheduler_grade_item_update($schedulerrecord);
    }
}


/**
 * Create or update the grade item of a scheduler, or delete it when grading is off (scale 0).
 *
 * @param object $scheduler scheduler record: id, name, scale, and course or courseid
 * @param mixed $grades optional array/object of grade(s); 'reset' means reset grades in gradebook
 * @return int 0 if ok, error code otherwise
 */
function scheduler_grade_item_update($scheduler, $grades = null) {
    global $CFG, $DB;
    require_once($CFG->libdir . '/gradelib.php');

    if (!isset($scheduler->courseid)) {
        $scheduler->courseid = $scheduler->course;
    }

    $moduleid = $DB->get_field('modules', 'id', ['name' => 'scheduler']);
    $cm = $DB->get_record('course_modules', ['module' => $moduleid, 'instance' => $scheduler->id], 'id, idnumber');

    if ($scheduler->scale == 0) {
        // Delete any grade item.
        scheduler_grade_item_delete($scheduler);
        return 0;
    } else {
        $params = ['itemname' => $scheduler->name];
        if ($cm) {
            // The ID number the teacher gave the activity, which core copies to the item.
            $params['idnumber'] = $cm->idnumber;
        }

        if ($scheduler->scale > 0) {
            $params['gradetype'] = GRADE_TYPE_VALUE;
            $params['grademax']  = $scheduler->scale;
            $params['grademin']  = 0;
        } else if ($scheduler->scale < 0) {
            $params['gradetype'] = GRADE_TYPE_SCALE;
            $params['scaleid']   = -$scheduler->scale;
        } else {
            $params['gradetype'] = GRADE_TYPE_TEXT; // Allow text comments only.
        }

        if ($grades === 'reset') {
            $params['reset'] = true;
            $grades = null;
        }

        return grade_update('mod/scheduler', $scheduler->courseid, 'mod', 'scheduler', $scheduler->id, 0, $grades, $params);
    }
}



/**
 * Update all grades in gradebook.
 */
function scheduler_upgrade_grades() {
    global $DB;

    $sql = "SELECT COUNT('x')
        FROM {scheduler} s, {course_modules} cm, {modules} m
        WHERE m.name='scheduler' AND m.id=cm.module AND cm.instance=s.id";
    $count = $DB->count_records_sql($sql);

    $sql = "SELECT s.*, cm.idnumber AS cmidnumber, s.course AS courseid
        FROM {scheduler} s, {course_modules} cm, {modules} m
        WHERE m.name='scheduler' AND m.id=cm.module AND cm.instance=s.id";
    $rs = $DB->get_recordset_sql($sql);
    if ($rs->valid()) {
        $pbar = new progress_bar('schedulerupgradegrades', 500, true);
        $i = 0;
        foreach ($rs as $scheduler) {
            $i++;
            upgrade_set_timeout(60 * 5); // Set up timeout, may also abort execution.
            scheduler_update_grades($scheduler);
            $pbar->update($i, $count, "Updating scheduler grades ($i/$count).");
        }

        upgrade_set_timeout(); // Reset to default timeout.
    }

    $rs->close();
}


/**
 * Delete grade item for given scheduler
 *
 * @param object $scheduler scheduler record: id, and course or courseid
 * @return int GRADE_UPDATE_OK, or another GRADE_UPDATE_* code from grade_update()
 */
function scheduler_grade_item_delete($scheduler) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    if (!isset($scheduler->courseid)) {
        $scheduler->courseid = $scheduler->course;
    }

    return grade_update('mod/scheduler', $scheduler->courseid, 'mod', 'scheduler', $scheduler->id, 0, null, ['deleted' => 1]);
}


/*
 * File API
 */

/**
 * Lists all browsable file areas
 *
 * @package  mod_scheduler
 * @category files
 * @param stdClass $course course object
 * @param stdClass $cm course module object
 * @param stdClass $context context object
 * @return array
 */
function scheduler_get_file_areas($course, $cm, $context) {
    return [
            'bookinginstructions' => get_string('bookinginstructions', 'scheduler'),
            'slotnote' => get_string('areaslotnote', 'scheduler'),
            'appointmentnote' => get_string('areaappointmentnote', 'scheduler'),
            'teachernote' => get_string('areateachernote', 'scheduler'),
    ];
}

/**
 * Whether a user may read the note files of a slot.
 *
 * Staff of the activity read the note of a slot they may see in the teacher view
 * ({@see \mod_scheduler\permission\scheduler_permissions::teacher_can_see_slot()}: their own, or any slot in their
 * group scope with canseeotherteachersbooking or manageallappointments). Anyone else, staff included, reads it as a
 * student, with appoint: the note of a slot they booked, or of one the slot list shows them
 * ({@see \mod_scheduler\model\scheduler::is_slot_visible_to_student()}): hidden slots, slots past the guard time
 * and, in group mode, slots of teachers outside the student's groups stay closed.
 *
 * @param scheduler $scheduler
 * @param \mod_scheduler\model\slot $slot
 * @param int $userid
 * @return bool
 */
function scheduler_can_see_slotnote(scheduler $scheduler, \mod_scheduler\model\slot $slot, int $userid): bool {
    $context = $scheduler->get_context();
    $staffcaps = [
        'mod/scheduler:attend',
        'mod/scheduler:manage',
        'mod/scheduler:manageallappointments',
        'mod/scheduler:canseeotherteachersbooking',
    ];
    if (\mod_scheduler\permission\permissions_manager::holds_any($staffcaps, $context, $userid)) {
        $permissions = new \mod_scheduler\permission\scheduler_permissions($context, $userid);
        if ($permissions->teacher_can_see_slot($slot)) {
            return true;
        }
    }

    return \mod_scheduler\permission\permissions_manager::holds('mod/scheduler:appoint', $context, $userid)
        && $scheduler->is_slot_visible_to_student($slot, $userid);
}

/**
 * The capabilities of which a user needs one to read any file of the activity.
 *
 * @return string[]
 */
function scheduler_file_capabilities(): array {
    return [
        'mod/scheduler:appoint',
        'mod/scheduler:attend',
        'mod/scheduler:canseeotherteachersbooking',
        'mod/scheduler:manageallappointments',
    ];
}

/**
 * Whether a user may read the files of one item of a file area: the one rule of the file browser
 * ({@see scheduler_get_file_info()}) and the pluginfile callback ({@see scheduler_pluginfile_resolve()}).
 *
 * The item must belong to the activity: a slot or appointment of another activity is refused.
 *
 * @param scheduler $scheduler
 * @param string $filearea
 * @param int $itemid the slot id (slotnote), the appointment id (appointmentnote, teachernote, studentfiles) or 0
 * @param int $userid
 * @return bool
 */
function scheduler_can_read_file(scheduler $scheduler, string $filearea, int $itemid, int $userid): bool {
    $context = $scheduler->get_context();
    if (!\mod_scheduler\permission\permissions_manager::holds_any(scheduler_file_capabilities(), $context, $userid)) {
        return false;
    }

    $permissions = new \mod_scheduler\permission\scheduler_permissions($context, $userid);
    try {
        switch ($filearea) {
            case 'bookinginstructions':
                return $itemid === 0;
            case 'slotnote':
                return scheduler_can_see_slotnote($scheduler, $scheduler->get_slot($itemid), $userid);
            case 'appointmentnote':
            case 'studentfiles':
                $used = $filearea === 'appointmentnote' ? $scheduler->uses_appointmentnotes() : $scheduler->uses_studentfiles();
                if (!$used) {
                    return false;
                }

                [, $app] = $scheduler->get_slot_appointment($itemid);
                return $app && $permissions->can_see_appointment($app);
            case 'teachernote':
                if (!$scheduler->uses_teachernotes()) {
                    return false;
                }

                [$slot, $app] = $scheduler->get_slot_appointment($itemid);
                // The slot's teacher may share one group with the reader and hold students of another.
                if ($app && !$permissions->appointment_in_scope($app)) {
                    return false;
                }
                return $app && $permissions->teacher_can_see_slot($slot);
            default:
                return false;
        }
    } catch (moodle_exception $e) {
        // Typically a slot or appointment that is not one of this activity's.
        return false;
    }
}

/**
 * File browsing support for scheduler module.
 *
 * Each file is returned only to a user who may see the slot or appointment it belongs to, by the same rules as
 * {@see scheduler_pluginfile_resolve()}.
 *
 * @param file_browser $browser
 * @param array $areas
 * @param stdClass $course
 * @param cm_info $cm
 * @param context $context
 * @param string $filearea
 * @param int $itemid
 * @param string $filepath
 * @param string $filename
 * @return file_info|null a scheduler_file_info for a whole area (null $itemid), a file_info_stored for a file,
 *         or null if not found or not allowed
 */
function scheduler_get_file_info($browser, $areas, $course, $cm, $context, $filearea, $itemid, $filepath, $filename) {
    global $CFG, $DB, $USER;

    // Note: 'intro' area is handled in file_browser automatically.

    if (!\mod_scheduler\permission\permissions_manager::holds_any(scheduler_file_capabilities(), $context, (int) $USER->id)) {
        return null;
    }

    require_once(dirname(__FILE__) . '/locallib.php');

    $validareas = array_keys(scheduler_get_file_areas($course, $cm, $context));
    if (!in_array($filearea, $validareas)) {
        return null;
    }

    if (is_null($itemid)) {
        return new scheduler_file_info($browser, $course, $cm, $context, $areas, $filearea);
    }

    try {
        $scheduler = scheduler::load_by_coursemodule_id($cm->id);
        $permissions = new \mod_scheduler\permission\scheduler_permissions($context, $USER->id);

        if (!scheduler_can_read_file($scheduler, $filearea, (int) $itemid, (int) $USER->id)) {
            return null;
        }

        $canwrite = false;
        if ($filearea === 'bookinginstructions') {
            $canwrite = has_capability('moodle/course:manageactivities', $context);
            $name = get_string('bookinginstructions', 'scheduler');
        } else if ($filearea === 'slotnote') {
            $canwrite = $permissions->can_edit_slot($scheduler->get_slot($itemid));
            $name = get_string('slot', 'scheduler') . ' ' . $itemid;
        } else {
            [, $app] = $scheduler->get_slot_appointment($itemid);
            $canwrite = $permissions->can_edit_notes($app);
            $name = get_string('appointment', 'scheduler') . ' ' . $itemid;
        }

        $fs = get_file_storage();
        $filepath = is_null($filepath) ? '/' : $filepath;
        $filename = is_null($filename) ? '.' : $filename;
        if (!$storedfile = $fs->get_file($context->id, 'mod_scheduler', $filearea, $itemid, $filepath, $filename)) {
            return null;
        }

        $urlbase = $CFG->wwwroot . '/pluginfile.php';
        return new file_info_stored($browser, $context, $storedfile, $urlbase, $name, true, true, $canwrite, false);
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Whether a file of an area is always sent as an attachment.
 *
 * Every area a user without the XSS risk can write (the student uploads and the note editors) is never rendered
 * in the site's origin, whatever the request asks; only 'bookinginstructions', which holders of RISK_XSS write,
 * keeps the requested mode.
 *
 * @param string $filearea
 * @param bool $requested the forcedownload the request asked for
 * @return bool
 */
function scheduler_pluginfile_forcedownload(string $filearea, bool $requested): bool {
    return $filearea !== 'bookinginstructions' || $requested;
}

/**
 * Find a file the current user may read, applying every access rule of {@see scheduler_pluginfile()}.
 *
 * @param stdClass $course course object
 * @param stdClass $cm course module object
 * @param context $context context object
 * @param string $filearea file area
 * @param array $args the item id, then the path of the file
 * @return stored_file|null null if the file does not exist or may not be read
 */
function scheduler_pluginfile_resolve($course, $cm, $context, $filearea, array $args): ?stored_file {
    global $USER;

    if ($context->contextlevel != CONTEXT_MODULE) {
        return null;
    }

    require_course_login($course, true, $cm);

    $entryid = (int) array_shift($args);
    $relativepath = implode('/', $args);

    try {
        $scheduler = scheduler::load_by_coursemodule_id($cm->id);
    } catch (dml_missing_record_exception $e) {
        return null;
    }

    if (!scheduler_can_read_file($scheduler, (string) $filearea, $entryid, (int) $USER->id)) {
        return null;
    }

    $fullpath = "/$context->id/mod_scheduler/$filearea/$entryid/$relativepath";

    $file = get_file_storage()->get_file_by_hash(sha1($fullpath));
    if (!$file || $file->is_directory()) {
        return null;
    }

    return $file;
}

/**
 * Serves the files embedded in various rich text fields, or uploaded by students
 *
 * @package  mod_scheduler
 * @category files
 * @param stdClass $course course object
 * @param stdClass $cm course module object
 * @param context $context context object
 * @param string $filearea file area
 * @param array $args extra arguments
 * @param bool $forcedownload whether or not force download
 * @param array $options additional options affecting the file serving
 * @return bool false if file not found, does not return if found - just send the file
 */
function scheduler_pluginfile(
    $course,
    $cm,
    $context,
    $filearea,
    $args,
    $forcedownload,
    array $options = []
) {
    $file = scheduler_pluginfile_resolve($course, $cm, $context, $filearea, $args);
    if (!$file) {
        return false;
    }

    send_stored_file($file, 0, 0, scheduler_pluginfile_forcedownload($filearea, (bool) $forcedownload), $options);
}

/**
 * This function receives a calendar event and returns the action associated with it, or null if there is none.
 *
 * Events with a null action are left out of the action event lists, such as the Timeline block on the Dashboard.
 *
 * @param calendar_event $event
 * @param \core_calendar\action_factory $factory
 * @return \core_calendar\local\event\entities\action_interface|null
 */
function mod_scheduler_core_calendar_provide_event_action(
    calendar_event $event,
    \core_calendar\action_factory $factory
) {
    $cm = get_fast_modinfo($event->courseid)->instances['scheduler'][$event->instance];

    $completion = new \completion_info($cm->get_course());

    $completiondata = $completion->get_data($cm, false);

    if ($completiondata->completionstate != COMPLETION_INCOMPLETE) {
        return null;
    }

    return $factory->create_instance(
        get_string('view'),
        new \moodle_url('/mod/scheduler/view.php', ['id' => $cm->id]),
        1,
        true
    );
}

/**
 * Get icon mapping for font-awesome.
 *
 * @return  array
 */
function mod_scheduler_get_fontawesome_icon_map() {
    return [
        'mod_scheduler:t/no' => 'fa-thumbs-down',
    ];
}

/**
 * Adds the statistics and export tab to the 'More' menu tab.
 *
 * @param settings_navigation $settings
 * @param navigation_node $schedulernode
 * @return void
 * @throws \core\exception\moodle_exception
 * @throws coding_exception
 */
function scheduler_extend_settings_navigation(
    settings_navigation $settings,
    navigation_node $schedulernode,
): void {
    global $USER;

    // Same capabilities as the teacher side of view.php, which serves these pages; keep in step.
    $cm = $settings->get_page()->cm;
    $context = context_module::instance($cm->id);

    $teachercapabilities = [
        'mod/scheduler:manage',
        'mod/scheduler:manageallappointments',
        'mod/scheduler:canseeotherteachersbooking',
    ];

    if (!\mod_scheduler\permission\permissions_manager::holds_any($teachercapabilities, $context, (int) $USER->id)) {
        return;
    }

    // Add tabs to more menu.
    $statisticsnode = $schedulernode->add(
        get_string('statistics', 'scheduler'),
        new moodle_url('/mod/scheduler/view.php', [
                    'id' => $cm->id,
                    'what' => 'viewstatistics',
                    'subpage' => 'overall',
            ]),
        navigation_node::TYPE_CUSTOM,
        null,
        'schedulerstatistics'
    );
    $statisticsnode->set_force_into_more_menu(true);

    $exportnode = $schedulernode->add(
        get_string('export', 'scheduler'),
        new moodle_url('/mod/scheduler/view.php', [
                    'id' => $cm->id,
                    'what' => 'export',
            ]),
        navigation_node::TYPE_CUSTOM,
        null,
        'schedulerexport'
    );
    $exportnode->set_force_into_more_menu(true);
}
