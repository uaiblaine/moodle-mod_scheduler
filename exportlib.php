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
 * Library for export functions
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_scheduler\model\scheduler;
use mod_scheduler\model\slot;
use mod_scheduler\model\appointment;

require_once($CFG->dirroot . '/lib/excellib.class.php');
require_once($CFG->dirroot . '/lib/odslib.class.php');
require_once($CFG->dirroot . '/lib/csvlib.class.php');
require_once($CFG->dirroot . '/lib/pdflib.php');
require_once($CFG->dirroot . '/user/profile/lib.php');

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

/**
 * A data field included in an export from Scheduler.
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class scheduler_export_field
{
    /** @var mixed renderer set through set_renderer(); the grade field formats grades with it */
    protected $renderer;

    /**
     * Set the renderer used to format values; export.php sets it on every selected field.
     *
     * @param mod_scheduler_renderer $renderer
     */
    public function set_renderer(mod_scheduler_renderer $renderer) {
        $this->renderer = $renderer;
    }

    /**
     * The plain text of a stored HTML value: tags removed and entities decoded, since every canvas escapes a cell
     * once itself (the HTML and PDF canvases through s()) and the others write it as text.
     *
     * @param string|null $html
     * @return string
     */
    protected function plain_text($html): string {
        return html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Is the field available in this scheduler?
     *
     * @param scheduler $scheduler
     * @return bool whether the field is available
     */
    public function is_available(scheduler $scheduler) {
        return true;
    }

    /**
     * Retrieve the unique id (a string) for this field
     *
     * The export form names the field's checkbox 'field-<id>', and get_header() reads the
     * lang string 'field-<id>' unless a subclass overrides it.
     *
     * @return string the field id, e.g. 'starttime'
     */
    abstract public function get_id();

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    abstract public function get_group();

    /**
     * Retrieve the header (in the sense of table header in the output)
     * used for this field.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return string the header for this field
     */
    public function get_header(scheduler $scheduler) {
        return get_string('field-' . $this->get_id(), 'scheduler');
    }

    /**
     * Retrieve the header (in the sense of table header in the output) as an array.
     * Needs to be overridden for multi-column fields only.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return array the header for this field
     */
    public function get_headers(scheduler $scheduler) {
        return [$this->get_header($scheduler)];
    }

    /**
     * Retrieve the label used in the configuration form to label this field.
     * By default, this equals the table header.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return string the form label for this field
     */
    public function get_formlabel(scheduler $scheduler) {
        return $this->get_header($scheduler);
    }

    /**
     * Retrieves the number of table columns used by this field (typically 1).
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the number of columns used
     */
    public function get_num_columns(scheduler $scheduler) {
        return 1;
    }

    /**
     * Retrieve the typical width (in characters) of this field.
     * This is used to set the width of columns in the output, where this is relevant.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the width of this field (number of characters per column)
     */
    public function get_typical_width(scheduler $scheduler) {
        return strlen($this->get_formlabel($scheduler));
    }

    /**
     * Does this field use wrapped text?
     *
     * @return bool whether wrapping is used for this field
     */
    public function is_wrapping() {
        return false;
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    abstract public function get_value(slot $slot, $appointment);

    /**
     * Retrieve the value of this field as an array.
     * Needs to be overridden for multi-column fields only.
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return array an array of strings containing the column values
     */
    public function get_values(slot $slot, $appointment) {
        return [$this->get_value($slot, $appointment)];
    }
}

/**
 * What a submitted export form asks for, as far as the user may have it.
 *
 * A posted field is kept only when it is available to the user here (identity fields, custom profile fields, notes);
 * 'all' (every teacher's slots) requires {@see scheduler_permissions::can_see_all_slots()} and is then bounded by the
 * groups the user may see. The user's own slots follow the active group of the page, as the slot list does.
 *
 * @param scheduler $scheduler
 * @param \mod_scheduler\permission\scheduler_permissions $permissions permissions of the current user
 * @param stdClass $data the submitted form data
 * @param int $activegroup the result of groups_get_activity_group(), 0 for "all"
 * @param mod_scheduler_renderer|null $renderer renderer set on every selected field
 * @return stdClass with 'fields' (scheduler_export_field[]), 'userid' (int, 0 for every teacher), 'groups' (int or
 *         int[], see {@see scheduler_export::build()}) and 'pageperteacher' (bool)
 * @throws moodle_exception nopermissions when 'all' is posted without the right to see every slot
 */
function scheduler_export_request(
    scheduler $scheduler,
    \mod_scheduler\permission\scheduler_permissions $permissions,
    stdClass $data,
    int $activegroup,
    ?mod_scheduler_renderer $renderer = null
): stdClass {
    global $USER;

    $request = new stdClass();
    $request->fields = [];
    foreach (scheduler_get_export_fields($scheduler) as $field) {
        $inputid = 'field-' . $field->get_id();
        if (isset($data->{$inputid}) && $data->{$inputid} == 1 && $field->is_available($scheduler)) {
            if ($renderer) {
                $field->set_renderer($renderer);
            }
            $request->fields[] = $field;
        }
    }

    $request->userid = (int) $USER->id;
    $request->groups = $activegroup;
    if (isset($data->includewhom) && $data->includewhom == 'all') {
        $permissions->ensure($permissions->can_see_all_slots());
        $request->userid = 0;
        // In separate groups a user in no group gets the active group 0, which would otherwise export everyone.
        $visible = \mod_scheduler\local\teacher\rules::for_current_user($scheduler)->get_visible_group_ids($activegroup);
        $request->groups = $visible ?? 0;
    }

    $request->pageperteacher = isset($data->paging) && $data->paging == 'perteacher';
    return $request;
}

/**
 * The groups among some that the current user may see in the scheduler: all of them when nothing bounds the user,
 * else those of the user's group restriction
 * ({@see \mod_scheduler\permission\scheduler_permissions::get_group_restriction()}), keys kept.
 *
 * @param scheduler $scheduler
 * @param array $groups group records keyed by id
 * @return array
 */
function scheduler_export_groups_in_scope(scheduler $scheduler, array $groups): array {
    global $USER;

    $permissions = new \mod_scheduler\permission\scheduler_permissions($scheduler->get_context(), (int) $USER->id);
    $restriction = $permissions->get_group_restriction();
    if ($restriction === null) {
        return $groups;
    }
    return array_filter($groups, fn($group) => in_array((int) $group->id, $restriction, true));
}

/**
 * Get a list of all export fields available.
 *
 * @param scheduler $scheduler
 * @return array the fields as an array of scheduler_export_field objects.
 */
function scheduler_get_export_fields(scheduler $scheduler) {
    $result = [];
    $result[] = new slotdate_field();
    $result[] = new scheduler_starttime_field();
    $result[] = new scheduler_endtime_field();
    $result[] = new scheduler_location_field();
    $result[] = new scheduler_teachername_field();
    $result[] = new scheduler_maxstudents_field();
    $result[] = new slotnotes_field();

    $result[] = new scheduler_student_field('studentfullname', 'fullname', 25);
    $result[] = new scheduler_student_field('studentfirstname', 'firstname');
    $result[] = new scheduler_student_field('studentlastname', 'lastname');
    $result[] = new scheduler_student_field('studentemail', 'email', 0, true);
    $result[] = new scheduler_student_field('studentusername', 'username', 0, true);
    $result[] = new scheduler_student_field('studentidnumber', 'idnumber', 0, true);

    $pfields = profile_get_custom_fields();
    foreach ($pfields as $id => $field) {
        $type = $field->datatype;
        $result[] = new scheduler_profile_field('profile_' . $id, $id, $type);
    }

    $result[] = new scheduler_groups_single_field();
    $result[] = new scheduler_groups_multi_field($scheduler);

    $result[] = new scheduler_attended_field();
    $result[] = new scheduler_grade_field();
    $result[] = new scheduler_appointmentnote_field();
    $result[] = new scheduler_teachernote_field();
    $result[] = new scheduler_studentnote_field();
    $result[] = new scheduler_filecount_field();

    return $result;
}


/**
 * Export field: Date of the slot
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class slotdate_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'date';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'slot';
    }

    /**
     * Retrieve the typical width (in characters) of this field.
     * This is used to set the width of columns in the output, where this is relevant.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the width of this field (number of characters per column)
     */
    public function get_typical_width(scheduler $scheduler) {
        return strlen(mod_scheduler_renderer::userdate(1)) + 3;
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        return mod_scheduler_renderer::userdate($slot->starttime);
    }
}

/**
 * Export field: Start time of the slot
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_starttime_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'starttime';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'slot';
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        return mod_scheduler_renderer::usertime($slot->starttime);
    }
}


/**
 * Export field: End time of the slot
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_endtime_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'endtime';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'slot';
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        return mod_scheduler_renderer::usertime($slot->endtime);
    }
}

/**
 * Export field: Full name of the teacher
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_teachername_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'teachername';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'slot';
    }

    /**
     * Retrieve the header (in the sense of table header in the output)
     * used for this field.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return string the header for this field
     */
    public function get_header(scheduler $scheduler) {
        return $scheduler->get_teacher_name(false);
    }

    /**
     * Retrieve the typical width (in characters) of this field.
     * This is used to set the width of columns in the output, where this is relevant.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the width of this field (number of characters per column)
     */
    public function get_typical_width(scheduler $scheduler) {
        return 20;
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        return fullname($slot->teacher);
    }
}

/**
 * Export field: Appointment location
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_location_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'location';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'slot';
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        // Plain text: each canvas escapes for its own format.
        return format_string($slot->appointmentlocation, true, ['escape' => false]);
    }
}

/**
 * Export field: Maximum number of students / appointments in the slot
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_maxstudents_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'maxstudents';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'slot';
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        if ($slot->exclusivity <= 0) {
            return get_string('unlimited', 'scheduler');
        } else {
            return $slot->exclusivity;
        }
    }
}

/**
 * Export field: A field in the student record (to be chosen via the constructor)
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_student_field extends scheduler_export_field
{
    /** @var mixed */
    protected $id;
    /** @var mixed */
    protected $studfield;
    /** @var mixed */
    protected $typicalwidth;
    /** @var mixed */
    protected $idfield;

    /**
     * Create an export field for one column of the student's user record.
     *
     * @param string $id export field id, e.g. 'studentemail'
     * @param mixed $studfield user record field to export, e.g. 'email', or 'fullname' for fullname()
     * @param int $typicalwidth column width in characters; 0 uses the length of the form label
     * @param bool $idfield whether this is a user identity field, offered only where
     *        {@see \core_user\fields::get_identity_fields()} lists $studfield for the current user
     */
    public function __construct($id, $studfield, $typicalwidth = 0, $idfield = false) {
        $this->id = $id;
        $this->studfield = $studfield;
        $this->typicalwidth = $typicalwidth;
        $this->idfield = $idfield;
    }

    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return $this->id;
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'student';
    }

    /**
     * Is the field available in this scheduler? An identity field only when the site shows it as user identity
     * and the current user holds moodle/site:viewuseridentity in the activity.
     *
     * @param scheduler $scheduler
     * @return bool
     */
    public function is_available(scheduler $scheduler) {
        if (!$this->idfield) {
            return true;
        }

        $identity = \core_user\fields::get_identity_fields($scheduler->get_context());
        return in_array($this->studfield, $identity, true);
    }

    /**
     * Retrieve the typical width (in characters) of this field.
     * This is used to set the width of columns in the output, where this is relevant.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the width of this field (number of characters per column)
     */
    public function get_typical_width(scheduler $scheduler) {
        if ($this->typicalwidth > 0) {
            return $this->typicalwidth;
        } else {
            return parent::get_typical_width($scheduler);
        }
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        if (! $appointment instanceof appointment) {
            return '';
        }

        $student = $appointment->get_student();
        if (is_null($student)) {
            return '';
        }

        if ($this->studfield == 'fullname') {
            return fullname($student);
        } else {
            return $student->{$this->studfield};
        }
    }
}

/**
 * Export field: A custom profile field in the student record
 *
 * @package    mod_scheduler
 * @copyright  2017 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_profile_field extends scheduler_export_field
{
    /** @var mixed */
    protected $id;
    /** @var mixed */
    protected $field;

    /**
     * Create a new export entry for a custom profile field.
     *
     * @param string $id the id of the field (for internal use)
     * @param int $fieldid id of the field in the database table
     * @param string $type data type of profile field to add
     */
    public function __construct($id, $fieldid, $type) {
        global $CFG;

        $this->id = $id;
        require_once($CFG->dirroot . '/user/profile/field/' . $type . '/field.class.php');
        $fieldclass = 'profile_field_' . $type;
        $fieldobj = new $fieldclass($fieldid, 0);
        $this->field = $fieldobj;
    }

    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return $this->id;
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'student';
    }

    /**
     * Is the field available in this scheduler? Follows the profile field's visibility setting for the
     * current user; get_value() checks it again for each student.
     *
     * @param scheduler $scheduler
     * @return bool|mixed
     */
    public function is_available(scheduler $scheduler) {
        return $this->field->is_visible();
    }

    /**
     * Retrieve the header (in the sense of table header in the output)
     * used for this field.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return string the header for this field
     */
    public function get_header(scheduler $scheduler) {
        return format_string($this->field->field->name);
    }

    /**
     * The column header as plain text; get_header() stays escaped for the export form's label.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return array the header for this field
     */
    public function get_headers(scheduler $scheduler) {
        return [format_string($this->field->field->name, true, ['escape' => false])];
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        if (
            !$appointment instanceof appointment || $appointment->studentid == 0
            || !context_user::instance($appointment->studentid, IGNORE_MISSING)
        ) {
            return '';
        }

        $this->field->set_userid($appointment->studentid);
        $this->field->load_data();
        if ($this->field->is_visible()) {
            $content = $this->field->display_data();
            return $this->plain_text($content);
        }

        return '';
    }
}


/**
 * Export field: Whether the appointment has been attended
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_attended_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'attended';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'appointment';
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        if (! $appointment instanceof appointment) {
            return '';
        }

        $str = $appointment->is_attended() ? get_string('yes') : get_string('no');
        return $str;
    }
}

/**
 * Export field: Slot notes
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class slotnotes_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'slotnotes';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'slot';
    }

    /**
     * Retrieve the typical width (in characters) of this field.
     * This is used to set the width of columns in the output, where this is relevant.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the width of this field (number of characters per column)
     */
    public function get_typical_width(scheduler $scheduler) {
        return 30;
    }

    /**
     * Does this field use wrapped text?
     *
     * @return bool whether wrapping is used for this field
     */
    public function is_wrapping() {
        return true;
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        return $this->plain_text($slot->notes);
    }
}

/**
 * Export field: Appointment notes
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_appointmentnote_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'appointmentnote';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'appointment';
    }

    /**
     * Retrieve the typical width (in characters) of this field.
     * This is used to set the width of columns in the output, where this is relevant.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the width of this field (number of characters per column)
     */
    public function get_typical_width(scheduler $scheduler) {
        return 30;
    }

    /**
     * Does this field use wrapped text?
     *
     * @return bool whether wrapping is used for this field
     */
    public function is_wrapping() {
        return true;
    }

    /**
     * Is the field available in this scheduler?
     *
     * @param scheduler $scheduler
     * @return bool
     */
    public function is_available(scheduler $scheduler) {
        return $scheduler->uses_appointmentnotes();
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        if (! $appointment instanceof appointment) {
            return '';
        }

        return $this->plain_text($appointment->appointmentnote);
    }
}

/**
 * Export field: Teacher notes
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_teachernote_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'teachernote';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'appointment';
    }

    /**
     * Retrieve the typical width (in characters) of this field.
     * This is used to set the width of columns in the output, where this is relevant.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the width of this field (number of characters per column)
     */
    public function get_typical_width(scheduler $scheduler) {
        return 30;
    }

    /**
     * Does this field use wrapped text?
     *
     * @return bool whether wrapping is used for this field
     */
    public function is_wrapping() {
        return true;
    }

    /**
     * Is the field available in this scheduler?
     *
     * @param scheduler $scheduler
     * @return bool
     */
    public function is_available(scheduler $scheduler) {
        return $scheduler->uses_teachernotes();
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        if (! $appointment instanceof appointment) {
            return '';
        }

        return $this->plain_text($appointment->teachernote);
    }
}

/**
 * Export field: Student-provided notes
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_studentnote_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'studentnote';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'appointment';
    }

    /**
     * Retrieve the typical width (in characters) of this field.
     * This is used to set the width of columns in the output, where this is relevant.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the width of this field (number of characters per column)
     */
    public function get_typical_width(scheduler $scheduler) {
        return 30;
    }

    /**
     * Does this field use wrapped text?
     *
     * @return bool whether wrapping is used for this field
     */
    public function is_wrapping() {
        return true;
    }

    /**
     * Is the field available in this scheduler?
     *
     * @param scheduler $scheduler
     * @return bool
     */
    public function is_available(scheduler $scheduler) {
        return $scheduler->uses_studentnotes();
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        if (! $appointment instanceof appointment) {
            return '';
        }

        return $this->plain_text($appointment->studentnote);
    }
}

/**
 * Export field: Number of student-provided files
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_filecount_field extends scheduler_export_field
{
    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'filecount';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'appointment';
    }

    /**
     * Retrieve the typical width (in characters) of this field.
     * This is used to set the width of columns in the output, where this is relevant.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the width of this field (number of characters per column)
     */
    public function get_typical_width(scheduler $scheduler) {
        return 2;
    }

    /**
     * Does this field use wrapped text?
     *
     * @return bool whether wrapping is used for this field
     */
    public function is_wrapping() {
        return false;
    }

    /**
     * Is the field available in this scheduler?
     *
     * @param scheduler $scheduler
     * @return bool
     */
    public function is_available(scheduler $scheduler) {
        return $scheduler->uses_studentfiles();
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        if (! $appointment instanceof appointment) {
            return '';
        }

        return $appointment->count_studentfiles();
    }
}

/**
 * Export field: Grade for the appointment
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_grade_field extends scheduler_export_field
{
    /** @var \mod_scheduler\local\teacher\rules[] the current user's rules, by scheduler id, once built */
    protected $rules = [];

    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'grade';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'appointment';
    }

    /**
     * Is the field available in this scheduler?
     *
     * @param scheduler $scheduler
     * @return bool
     */
    public function is_available(scheduler $scheduler) {
        return $scheduler->uses_grades();
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        if (! $appointment instanceof appointment) {
            return '';
        }

        // A grade the gradebook hides from the user leaves the cell empty, not "No grade".
        $scheduler = $slot->get_scheduler();
        $this->rules[(int) $scheduler->id] ??= \mod_scheduler\local\teacher\rules::for_current_user($scheduler);
        if (!$this->rules[(int) $scheduler->id]->can_view_grade($appointment)) {
            return '';
        }

        return $this->plain_text($this->renderer->format_grade($slot->get_scheduler(), $appointment->grade));
    }
}

/**
 * Export field: Student groups (in one column)
 *
 * @package    mod_scheduler
 * @copyright  2018 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_groups_single_field extends scheduler_export_field
{
    /** @var array[] the groups the current user may see, by scheduler id, once read */
    protected $groupsinscope = [];

    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'groupssingle';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'student';
    }

    /**
     * Is the field available in this scheduler? Only when the course has groups in the activity's
     * grouping (any group when the activity has no grouping).
     *
     * @param scheduler $scheduler
     * @return bool
     */
    public function is_available(scheduler $scheduler) {
        return count($this->groups_in_scope($scheduler)) > 0;
    }

    /**
     * The groups of the activity's grouping (any group when it has none) that the current user may see
     * ({@see scheduler_export_groups_in_scope()}), read once per scheduler.
     *
     * @param scheduler $scheduler
     * @return array group records keyed by id
     */
    protected function groups_in_scope(scheduler $scheduler): array {
        if (!array_key_exists((int) $scheduler->id, $this->groupsinscope)) {
            $groups = groups_get_all_groups($scheduler->courseid, 0, $scheduler->get_cm()->groupingid);
            $this->groupsinscope[(int) $scheduler->id] = scheduler_export_groups_in_scope($scheduler, $groups);
        }
        return $this->groupsinscope[(int) $scheduler->id];
    }

    /**
     * Retrieve the label used in the configuration form to label this field.
     * By default, this equals the table header.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return string the form label for this field
     */
    public function get_formlabel(scheduler $scheduler) {
        return get_string('field-groupssingle-label', 'scheduler');
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        if (! $appointment instanceof appointment) {
            return '';
        }

        $scheduler = $slot->get_scheduler();
        $groups = groups_get_user_groups($scheduler->courseid, $appointment->studentid);
        $groupingid = $scheduler->get_cm()->groupingid;
        $visible = $this->groups_in_scope($scheduler);
        $gn = [];
        foreach ($groups[$groupingid] ?? [] as $groupid) {
            if (array_key_exists($groupid, $visible)) {
                $gn[] = groups_get_group_name($groupid);
            }
        }

        return implode(',', $gn);
    }
}

/**
 * Export field: Student groups (in several columns)
 *
 * @package    mod_scheduler
 * @copyright  2018 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_groups_multi_field extends scheduler_export_field
{
    /** @var mixed */
    protected $coursegroups;

    /**
     * Load the course groups that become this field's columns: those of the activity's grouping, or all
     * groups when it has none, that the current user may see ({@see scheduler_export_groups_in_scope()}).
     *
     * @param scheduler $scheduler
     */
    public function __construct(scheduler $scheduler) {
        $groups = groups_get_all_groups($scheduler->courseid, 0, $scheduler->get_cm()->groupingid);
        $this->coursegroups = scheduler_export_groups_in_scope($scheduler, $groups);
    }

    /**
     * Retrieve the unique id (a string) for this field
     */
    public function get_id() {
        return 'groupsmulti';
    }

    /**
     * Retrieve the group that this field belongs to -
     * either 'slot' or 'student' or 'appointment',
     *
     * @return string the group id as above
     */
    public function get_group() {
        return 'student';
    }

    /**
     * Is the field available in this scheduler?
     *
     * @param scheduler $scheduler
     * @return bool
     */
    public function is_available(scheduler $scheduler) {
        return count($this->coursegroups) > 0;
    }

    /**
     * Retrieves the number of table columns used by this field (typically 1).
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return int the number of columns used
     */
    public function get_num_columns(scheduler $scheduler) {
        return count($this->coursegroups);
    }

    /**
     * Retrieve the header (in the sense of table header in the output) as an array.
     * Needs to be overridden for multi-column fields only.
     *
     * @param scheduler $scheduler the scheduler instance in question
     * @return array the header for this field
     */
    public function get_headers(scheduler $scheduler) {
        $result = [];
        foreach ($this->coursegroups as $group) {
            $result[] = format_string($group->name, true, ['escape' => false]);
        }

        return $result;
    }

    /**
     * Retrieve the value of this field in a particular data record
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return string the value of this field for the given data
     */
    public function get_value(slot $slot, $appointment) {
        return '';
    }

    /**
     * Retrieve the value of this field as an array.
     * Needs to be overridden for multi-column fields only.
     *
     * @param slot $slot the scheduler slot to get data from
     * @param mixed $appointment the appointment to evaluate (may be null for an empty slot)
     * @return array an array of strings containing the column values
     */
    public function get_values(slot $slot, $appointment) {
        if (! $appointment instanceof appointment) {
            return array_fill(0, count($this->coursegroups), '');
        }

        $usergroups = groups_get_user_groups($slot->get_scheduler()->courseid, $appointment->studentid)[0];
        $result = [];
        foreach ($this->coursegroups as $group) {
            $key = in_array($group->id, $usergroups) ? 'yes' : 'no';
            $result[] = get_string($key);
        }

        return $result;
    }
}

/**
 * An "output device" for scheduler exports
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class scheduler_canvas
{
    /**
     * @var mixed format instructions for header: a MoodleExcelFormat or MoodleODSFormat, or a format name
     *      ('header') on the text-based canvases
     */
    public $formatheader;

    /**
     * @var mixed format instructions for boldface text (same kinds as $formatheader)
     */
    public $formatbold;

    /**
     * @var mixed format instructions for boldface italic text (same kinds as $formatheader)
     */
    public $formatboldit;

    /**
     * @var mixed format instructions for text with line wrapping (same kinds as $formatheader)
     */
    public $formatwrap;

    /**
     * Start a new page (tab, etc.) with an optional title.
     *
     * @param mixed $title the title of the page
     */
    abstract public function start_page($title);

    /**
     * Write a string into a certain position of the canvas.
     *
     * @param mixed $row the row into which to write (starts with 0)
     * @param mixed $col the column into which to write (starts with 0)
     * @param mixed $str the string to write
     * @param mixed $format the format to use (one of the $format... fields of this object), can be null
     */
    abstract public function write_string($row, $col, $str, $format);

    /**
     * Write a number into a certain position of the canvas.
     *
     * @param mixed $row the row into which to write (starts with 0)
     * @param mixed $col the column into which to write (starts with 0)
     * @param mixed $num the number to write
     * @param mixed $format the format to use (one of the $format... fields of this object), can be null
     */
    abstract public function write_number($row, $col, $num, $format);

    /**
     * Merge a range of cells in the same row.
     *
     * @param mixed $row the row in which to merge
     * @param mixed $fromcol the first column to merge
     * @param mixed $tocol the last column to merge
     */
    abstract public function merge_cells($row, $fromcol, $tocol);

    /**
     * Set the width of a particular column. (This will make sense only for certain output formats,
     * it can be ignored otherwise.)
     *
     * @param int $col the affected column
     * @param int $width the width of that column
     */
    public function set_column_width($col, $width) {
        // Ignore widths by default.
    }

    /**
     * @var string title of the output file
     */
    protected $title;

    /**
     * Set the title of the entire output file.
     *
     * This is stored in the field $title, and can be used as appropriate for the particular implementation.
     *
     * @param string $title the title to set
     */
    public function set_title($title) {
        $this->title = $title;
    }

    /**
     * Send the output file via HTTP, as a downloadable file.
     *
     * @param string $filename the file name to send
     */
    abstract public function send($filename);
}

/**
 * Output device: Excel file
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_excel_canvas extends scheduler_canvas
{
    /** @var mixed */
    protected $workbook;
    /** @var mixed */
    protected $worksheet;

    /**
     * scheduler_excel_canvas constructor.
     */
    public function __construct() {

        // Create a workbook.
        $this->workbook = new MoodleExcelWorkbook("-");

        // Set up formats.
        $this->formatheader = $this->workbook->add_format();
        $this->formatbold = $this->workbook->add_format();
        $this->formatbold = $this->workbook->add_format();
        $this->formatboldit = $this->workbook->add_format();
        $this->formatwrap = $this->workbook->add_format();
        $this->formatheader->set_bold();
        $this->formatbold->set_bold();
        $this->formatboldit->set_bold();
        $this->formatboldit->set_italic();
        $this->formatwrap->set_text_wrap();
    }

    /**
     * Start a new page (tab, etc.) with an optional title.
     *
     * @param mixed $title the title of the page
     */
    public function start_page($title) {
        $this->worksheet = $this->workbook->add_worksheet($title);
    }

    /**
     * Start an unnamed sheet unless one is open: scheduler_export::build() starts named pages only for one page per teacher.
     */
    private function ensure_open_page() {
        if (!$this->worksheet) {
            $this->start_page('');
        }
    }

    /**
     * Write a string into a certain position of the canvas.
     *
     * @param mixed $row the row into which to write (starts with 0)
     * @param mixed $col the column into which to write (starts with 0)
     * @param mixed $str the string to write
     * @param mixed $format the format to use (one of the $format... fields of this object), can be null
     */
    public function write_string($row, $col, $str, $format = null) {
        $this->ensure_open_page();
        $this->worksheet->write_string($row, $col, $str, $format);
    }

    /**
     * Write a number into a certain position of the canvas.
     *
     * @param mixed $row the row into which to write (starts with 0)
     * @param mixed $col the column into which to write (starts with 0)
     * @param mixed $num the number to write
     * @param mixed $format the format to use (one of the $format... fields of this object), can be null
     */
    public function write_number($row, $col, $num, $format = null) {
        $this->ensure_open_page();
        $this->worksheet->write_number($row, $col, $num, $format);
    }

    /**
     * Merge a range of cells in the same row.
     *
     * @param mixed $row the row in which to merge
     * @param mixed $fromcol the first column to merge
     * @param mixed $tocol the last column to merge
     */
    public function merge_cells($row, $fromcol, $tocol) {
        $this->ensure_open_page();
        $this->worksheet->merge_cells($row, $fromcol, $row, $tocol);
    }

    /**
     * Set the width of a particular column. (This will make sense only for certain output formats,
     * it can be ignored otherwise.)
     *
     * @param int $col the affected column
     * @param int $width the width of that column
     */
    public function set_column_width($col, $width) {
        $this->worksheet->set_column($col, $col, $width);
    }

    /**
     * Send the output file via HTTP, as a downloadable file.
     *
     * @param string $filename the file name to send
     */
    public function send($filename) {
        $this->workbook->send($filename);
        $this->workbook->close();
    }
}

/**
 * Output device: ODS file
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_ods_canvas extends scheduler_canvas
{
    /** @var mixed */
    protected $workbook;
    /** @var mixed */
    protected $worksheet;

    /**
     * scheduler_ods_canvas constructor.
     */
    public function __construct() {

        // Create a workbook.
        $this->workbook = new MoodleODSWorkbook("-");

        // Set up formats.
        $this->formatheader = $this->workbook->add_format();
        $this->formatbold = $this->workbook->add_format();
        $this->formatboldit = $this->workbook->add_format();
        $this->formatwrap = $this->workbook->add_format();
        $this->formatheader->set_bold();
        $this->formatbold->set_bold();
        $this->formatboldit->set_bold();
        $this->formatboldit->set_italic();
        $this->formatwrap->set_text_wrap();
    }

    /**
     * Start a new page (tab, etc.) with an optional title.
     *
     * @param mixed $title the title of the page
     */
    public function start_page($title) {
        $this->worksheet = $this->workbook->add_worksheet($title);
    }

    /**
     * Start an unnamed sheet unless one is open: scheduler_export::build() starts named pages only for one page per teacher.
     */
    private function ensure_open_page() {
        if (!$this->worksheet) {
            $this->start_page('');
        }
    }

    /**
     * Write a string into a certain position of the canvas.
     *
     * @param mixed $row the row into which to write (starts with 0)
     * @param mixed $col the column into which to write (starts with 0)
     * @param mixed $str the string to write
     * @param mixed $format the format to use (one of the $format... fields of this object), can be null
     */
    public function write_string($row, $col, $str, $format = null) {
        $this->ensure_open_page();
        $this->worksheet->write_string($row, $col, $str, $format);
    }

    /**
     * Write a number into a certain position of the canvas.
     *
     * @param mixed $row the row into which to write (starts with 0)
     * @param mixed $col the column into which to write (starts with 0)
     * @param mixed $num the number to write
     * @param mixed $format the format to use (one of the $format... fields of this object), can be null
     */
    public function write_number($row, $col, $num, $format = null) {
        $this->ensure_open_page();
        $this->worksheet->write_number($row, $col, $num, $format);
    }

    /**
     * Merge a range of cells in the same row.
     *
     * @param mixed $row the row in which to merge
     * @param mixed $fromcol the first column to merge
     * @param mixed $tocol the last column to merge
     */
    public function merge_cells($row, $fromcol, $tocol) {
        $this->ensure_open_page();
        $this->worksheet->merge_cells($row, $fromcol, $row, $tocol);
    }

    /**
     * Set the width of a particular column. (This will make sense only for certain output formats,
     * it can be ignored otherwise.)
     *
     * @param int $col the affected column
     * @param int $width the width of that column
     */
    public function set_column_width($col, $width) {
        $this->worksheet->set_column($col, $col, $width);
    }

    /**
     * Send the output file via HTTP, as a downloadable file.
     *
     * @param string $filename the file name to send
     */
    public function send($filename) {
        $this->workbook->send($filename);
        $this->workbook->close();
    }
}


/**
 * An output device that is based on first collecting all text in an array.
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class scheduler_cached_text_canvas extends scheduler_canvas
{
    /** @var mixed */
    protected $pages;
    /** @var mixed */
    protected $curpage;

    /**
     * scheduler_cached_text_canvas constructor.
     */
    public function __construct() {

        $this->formatheader = 'header';
        $this->formatbold = 'bold';
        $this->formatboldit = 'boldit';
        $this->formatwrap = 'wrap';

        $this->start_page('');
    }

    /**
     * Number of columns on a page: one more than the highest column index written.
     *
     * @param mixed $page a page from $this->pages
     * @return int
     */
    protected function get_col_count($page) {
        $maxcol = 0;
        foreach ($page->cells as $rownum => $row) {
            foreach ($row as $colnum => $col) {
                if ($colnum > $maxcol) {
                    $maxcol = $colnum;
                }
            }
        }

        return $maxcol + 1;
    }

    /**
     * Number of rows on a page, header row included: one more than the highest row index written.
     *
     * @param mixed $page a page from $this->pages
     * @return int
     */
    protected function get_row_count($page) {
        $maxrow = 0;
        foreach ($page->cells as $rownum => $row) {
            if ($rownum > $maxrow) {
                $maxrow = $rownum;
            }
        }

        return $maxrow + 1;
    }

    /**
     * Each column's share of the page's total column width, in whole percent (0 where no width was set).
     *
     * @param mixed $page a page from $this->pages
     * @return array percentages indexed by column number
     */
    protected function compute_relative_widths($page) {
        $cols = $this->get_col_count($page);
        $sum = 0;
        foreach ($page->columnwidths as $width) {
            $sum += $width;
        }

        $relwidths = [];
        for ($col = 0; $col < $cols; $col++) {
            if ($sum > 0 && isset($page->columnwidths[$col])) {
                $relwidths[$col] = (int) ($page->columnwidths[$col] / $sum * 100);
            } else {
                $relwidths[$col] = 0;
            }
        }

        return $relwidths;
    }

    /**
     * Start a new page (tab, etc.) with an optional title.
     *
     * @param mixed $title the title of the page
     */
    public function start_page($title) {
        $onemptypage = $this->curpage &&  !$this->curpage->cells && !$this->curpage->mergers && !$this->curpage->title;
        if ($onemptypage) {
            $this->curpage->title = $title;
        } else {
            $newpage = new stdClass();
            $newpage->title = $title;
            $newpage->cells = [];
            $newpage->formats = [];
            $newpage->mergers = [];
            $newpage->columnwidths = [];
            $this->pages[] = $newpage;
            $this->curpage = $newpage;
        }
    }

    /**
     * Write a string into a certain position of the canvas.
     *
     * @param mixed $row the row into which to write (starts with 0)
     * @param mixed $col the column into which to write (starts with 0)
     * @param mixed $str the string to write
     * @param mixed $format the format to use (one of the $format... fields of this object), can be null
     */
    public function write_string($row, $col, $str, $format = null) {
        $this->curpage->cells[$row][$col] = $str;
        $this->curpage->formats[$row][$col] = $format;
    }

    /**
     * Write a number into a certain position of the canvas.
     *
     * @param mixed $row the row into which to write (starts with 0)
     * @param mixed $col the column into which to write (starts with 0)
     * @param mixed $num the number to write
     * @param mixed $format the format to use (one of the $format... fields of this object), can be null
     */
    public function write_number($row, $col, $num, $format = null) {
        $this->write_string($row, $col, $num, $format);
    }

    /**
     * Merge a range of cells in the same row.
     *
     * @param mixed $row the row in which to merge
     * @param mixed $fromcol the first column to merge
     * @param mixed $tocol the last column to merge
     */
    public function merge_cells($row, $fromcol, $tocol) {
        $this->curpage->mergers[$row][$fromcol] = $tocol - $fromcol + 1;
    }

    /**
     * Set the width of a particular column. (This will make sense only for certain output formats,
     * it can be ignored otherwise.)
     *
     * @param int $col the affected column
     * @param int $width the width of that column
     */
    public function set_column_width($col, $width) {
        $this->curpage->columnwidths[$col] = $width;
    }
}

/**
 * Output device: HTML file
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_html_canvas extends scheduler_cached_text_canvas
{
    /**
     * Render every page as an HTML table.
     *
     * @param mixed $rowcutoff maximum number of rows per page, header row included; 0 for no limit
     * @param bool $usetitle whether to print the export title as a heading
     * @return string
     */
    public function as_html($rowcutoff, $usetitle = true) {
        global $OUTPUT;

        $o = '';

        // Titles and cells are plain text.
        if ($usetitle && $this->title) {
            $o .= html_writer::tag('h1', s($this->title));
        }

        foreach ($this->pages as $page) {
            if ($page->title) {
                $o .= html_writer::tag('h2', s($page->title));
            }

            // Find extent of the table.
            $rows = $this->get_row_count($page);
            $cols = $this->get_col_count($page);
            if ($rowcutoff && $rows > $rowcutoff) {
                $rows = $rowcutoff;
            }

            $relwidths = $this->compute_relative_widths($page);

            $table = new html_table();
            $table->cellpadding = 3;
            for ($row = 0; $row < $rows; $row++) {
                $hrow = new html_table_row();
                $col = 0;
                while ($col < $cols) {
                    $span = 1;
                    if (isset($page->mergers[$row][$col])) {
                        $mergewidth = (int) $page->mergers[$row][$col];
                        if ($mergewidth >= 1) {
                            $span = $mergewidth;
                        }
                    }

                    $cell = new html_table_cell('');
                    $text = '';
                    if (isset($page->cells[$row][$col])) {
                        $text = s($page->cells[$row][$col]);
                    }

                    if (isset($page->formats[$row][$col])) {
                        $cell->header = ($page->formats[$row][$col] == 'header');
                        if ($page->formats[$row][$col] == 'boldit') {
                            $text = html_writer::tag('i', $text);
                            $text = html_writer::tag('b', $text);
                        }

                        if ($page->formats[$row][$col] == 'bold') {
                            $text = html_writer::tag('b', $text);
                        }
                    }

                    if ($span > 1) {
                        $cell->colspan = $span;
                    }

                    if ($row == 0 && $relwidths[$col] > 0) {
                        $cell->style = 'width: ' . $relwidths[$col] . '%';
                    }

                    $cell->text = $text;
                    $hrow->cells[] = $cell;
                    $col = $col + $span;
                }

                $table->data[] = $hrow;
            }

            $o .= html_writer::table($table);
        }

        return $o;
    }

    /**
     * Send the output file via HTTP, as a downloadable file.
     *
     * @param string $filename the file name to send
     */
    public function send($filename) {
        global $OUTPUT, $PAGE;
        $PAGE->set_pagelayout('print');
        echo $OUTPUT->header();
        echo $this->as_html(0, true);
        echo $OUTPUT->footer();
    }
}

/**
 * Output device: CSV (text) file
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_csv_canvas extends scheduler_cached_text_canvas
{
    /** @var mixed */
    protected $delimiter;

    /**
     * scheduler_csv_canvas constructor.
     *
     * @param mixed $delimiter separator name as csv_export_writer takes it: 'comma', 'colon', 'semicolon' or 'tab'
     */
    public function __construct($delimiter) {
        parent::__construct();
        $this->delimiter = $delimiter;
    }

    /**
     * Send the output file via HTTP, as a downloadable file.
     *
     * @param string $filename the file name to send
     */
    public function send($filename) {

        $writer = new csv_export_writer($this->delimiter);
        $writer->set_filename($filename);

        foreach ($this->pages as $page) {
            if ($page->title) {
                $writer->add_data(['*** ' . $page->title . ' ***']);
            }

            // Find extent of the table.
            $rows = $this->get_row_count($page);
            $cols = $this->get_col_count($page);

            for ($row = 0; $row < $rows; $row++) {
                $data = [];
                $col = 0;
                while ($col < $cols) {
                    if (isset($page->cells[$row][$col])) {
                        $data[] = $page->cells[$row][$col];
                    } else {
                        $data[] = '';
                    }

                    $span = 1;
                    if (isset($page->mergers[$row][$col])) {
                        $mergewidth = (int) $page->mergers[$row][$col];
                        if ($mergewidth >= 1) {
                            $span = $mergewidth;
                        }
                    }

                    $col += $span;
                }

                $writer->add_data($data);
            }
        }

        $writer->download_file();
    }
}

/**
 * Output device: PDF file
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_pdf_canvas extends scheduler_cached_text_canvas
{
    /** @var mixed */
    protected $orientation;

    /**
     * scheduler_pdf_canvas constructor.
     *
     * @param mixed $orientation page orientation: 'P' for portrait or 'L' for landscape
     */
    public function __construct($orientation) {
        parent::__construct();
        $this->orientation = $orientation;
    }

    /**
     * Send the output file via HTTP, as a downloadable file.
     *
     * @param string $filename the file name to send
     */
    public function send($filename) {

        $doc = new pdf($this->orientation);
        if ($this->title) {
            $doc->setHeaderData('', 0, $this->title);
            $doc->setPrintHeader(true);
        } else {
            $doc->setPrintHeader(false);
        }

        $doc->setPrintFooter(false);

        foreach ($this->pages as $page) {
            $doc->AddPage();
            if ($page->title) {
                $doc->writeHtml('<h2>' . s($page->title) . '</h2>');
            }

            // Find extent of the table.
            $rows = $this->get_row_count($page);
            $cols = $this->get_col_count($page);
            $relwidths = $this->compute_relative_widths($page);

            $o = html_writer::start_tag('table', ['border' => 1, 'cellpadding' => 1]);
            for ($row = 0; $row < $rows; $row++) {
                $o .= html_writer::start_tag('tr');
                $col = 0;
                while ($col < $cols) {
                    $span = 1;
                    if (isset($page->mergers[$row][$col])) {
                        $mergewidth = (int) $page->mergers[$row][$col];
                        if ($mergewidth >= 1) {
                            $span = $mergewidth;
                        }
                    }

                    $opts = [];
                    if ($row == 0 && $relwidths[$col] > 0) {
                        $opts['width'] = $relwidths[$col] . '%';
                    }

                    if ($span > 1) {
                        $opts['colspan'] = $span;
                    }

                    $o .= html_writer::start_tag('td', $opts);
                    $cell = '';
                    if (isset($page->cells[$row][$col])) {
                        $cell = s($page->cells[$row][$col]);
                        if (isset($page->formats[$row][$col])) {
                            $thisformat = $page->formats[$row][$col];
                            if ($thisformat == 'header') {
                                $cell = html_writer::tag('b', $cell);
                            } else if ($thisformat == 'boldit') {
                                $cell = html_writer::tag('i', $cell);
                            }
                        }
                    }

                    $o .= $cell;

                    $o .= html_writer::end_tag('td');

                    $col += $span;
                }

                $o .= html_writer::end_tag('tr');
            }

            $o .= html_Writer::end_tag('table');
            $doc->writeHtml($o);
        }

        $doc->Output($filename . '.pdf');
    }
}

/**
 * A class that generates the export file with given settings.
 *
 * @package    mod_scheduler
 * @copyright  2016 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler_export
{
    /**
     * @var scheduler_canvas the canvas used for output
     */
    protected $canvas;

    /**
     * @var int[]|null ids of the groups whose students' appointments are exported; null exports every appointment
     */
    protected $groupfilter = null;

    /**
     * @var int[]|null ids of the students of the page being built whose appointments are exported, from
     *      {@see $groupfilter}; null exports every appointment
     */
    protected $studfilter = null;

    /**
     * Create a new export with a given canvas
     *
     * @param scheduler_canvas $canvas the canvas to use
     */
    public function __construct(scheduler_canvas $canvas) {
        $this->canvas = $canvas;
    }

    /**
     * Build the output on the canvas.
     *
     * @param scheduler $scheduler the scheduler to export
     * @param array $fields the fields to include
     * @param string $mode output mode: 'onelineperslot', 'onelineperappointment' or 'appointmentsgrouped'
     * @param int $userid id of the teacher to export for, 0 if slots for all teachers are exported
     * @param int|array $groupid group id, 0 if none: only slots whose teacher is a member, and only appointments of
     *        students who are members, are exported; an array of group ids does the same for any of those groups,
     *        and an empty array exports no slot
     * @param mixed $timerange 0 for all slots, 1 for slots starting in the future, 2 for past slots
     * @param bool $includeempty whether to include slots without appointments
     * @param bool $pageperteacher whether one page should be used for each teacher
     */
    public function build(
        scheduler $scheduler,
        array $fields,
        $mode,
        $userid,
        $groupid,
        $timerange,
        $includeempty,
        $pageperteacher
    ) {
        $groupids = is_array($groupid) ? array_map('intval', $groupid) : ($groupid ? [(int) $groupid] : null);
        $this->groupfilter = $groupids;

        $this->canvas->set_title(format_string($scheduler->name, true, ['escape' => false]));
        if ($userid) {
            $slots = $this->fetch_slots($scheduler, (int) $userid, $groupids, $timerange);
            $this->build_page($scheduler, $fields, $slots, $mode, $includeempty);
        } else if ($pageperteacher) {
            // A page per teacher whose slots the user may see: a page title names its teacher.
            $teachers = \mod_scheduler\local\teacher\rules::for_current_user($scheduler)->teachers_in_scope(
                $scheduler->get_teachers()
            );
            foreach ($teachers as $teacher) {
                $slots = $this->fetch_slots($scheduler, (int) $teacher->id, $groupids, $timerange);
                $title = fullname($teacher);
                $this->canvas->start_page($title);
                $this->build_page($scheduler, $fields, $slots, $mode, $includeempty);
            }
        } else {
            $slots = $this->fetch_slots($scheduler, 0, $groupids, $timerange);
            $this->build_page($scheduler, $fields, $slots, $mode, $includeempty);
        }
    }

    /**
     * The slots of a teacher, or of every teacher, whose teacher is a member of one of the groups.
     *
     * @param scheduler $scheduler
     * @param int $teacherid 0 for every teacher
     * @param int[]|null $groupids null for no group condition; empty for no slot
     * @param mixed $timerange see build()
     * @return slot[] by start time
     */
    protected function fetch_slots(scheduler $scheduler, int $teacherid, ?array $groupids, $timerange): array {
        if ($groupids === null) {
            return $scheduler->get_slots_for_teacher($teacherid, 0, '', '', $timerange);
        }

        $slots = [];
        foreach ($groupids as $gid) {
            foreach ($scheduler->get_slots_for_teacher($teacherid, $gid, '', '', $timerange) as $slot) {
                $slots[(int) $slot->id] = $slot;
            }
        }
        if (count($groupids) > 1) {
            uasort($slots, function ($a, $b) {
                return [$a->starttime, $a->duration, $a->teacherid] <=> [$b->starttime, $b->duration, $b->teacherid];
            });
        }
        return array_values($slots);
    }

    /**
     * Write a page of output to the canvas.
     * (Pages correspond to "tabs" in spreadsheet format, not to printed pages.)
     *
     * @param scheduler $scheduler the scheduler being exported
     * @param array $fields the fields to include
     * @param array $slots the slots to include
     * @param string $mode output mode, see build()
     * @param bool $includeempty whether to include slots without appointments
     */
    protected function build_page(scheduler $scheduler, array $fields, array $slots, $mode, $includeempty) {

        // Output the header.
        $row = 0;
        $col = 0;
        foreach ($fields as $field) {
            if ($field->get_group() != 'slot' || $mode != 'appointmentsgrouped') {
                $headers = $field->get_headers($scheduler);
                $numcols = $field->get_num_columns($scheduler);
                for ($i = 0; $i < $numcols; $i++) {
                    $this->canvas->write_string($row, $col + $i, $headers[$i], $this->canvas->formatheader);
                    $this->canvas->set_column_width($col + $i, $field->get_typical_width($scheduler));
                }

                $col = $col + $numcols;
            }
        }

        $row++;

        // The students of the page who are members of the chosen groups, by the membership rule of the appointment
        // scope (scheduler_permissions::appointment_in_scope()), read once for the page.
        $this->studfilter = null;
        if ($this->groupfilter !== null) {
            $studentids = [];
            foreach ($slots as $slot) {
                foreach ($slot->get_appointments() as $app) {
                    $studentids[] = (int) $app->studentid;
                }
            }
            $this->studfilter = \mod_scheduler\local\teacher\rules::filter_users_in_groups($studentids, $this->groupfilter);
        }

        // Output the data rows.
        foreach ($slots as $slot) {
            $appts = $slot->get_appointments();
            if ($this->studfilter !== null) {
                // An empty filter keeps no appointment, unlike slot::get_appointments() which reads it as none.
                $appts = array_values(array_filter($appts, fn($app) => in_array($app->studentid, $this->studfilter)));
            }
            if ($mode == 'appointmentsgrouped') {
                if ($appts || $includeempty) {
                    $this->write_row_summary($row, $slot, $fields);
                    $row++;
                }

                foreach ($appts as $appt) {
                    $this->write_row($row, $slot, $appt, $fields, false);
                    $row++;
                }
            } else {
                if ($appts) {
                    if ($mode == 'onelineperappointment') {
                        foreach ($appts as $appt) {
                            $this->write_row($row, $slot, $appt, $fields, true);
                            $row++;
                        }
                    } else {
                        $this->write_row($row, $slot, $appts[0], $fields, true, count($appts) > 1);
                        $row++;
                    }
                } else if ($includeempty) {
                    $this->write_row($row, $slot, null, $fields, true);
                    $row++;
                }
            }
        }
    }

    /**
     * Write a row of the export to the canvas
     * @param int $row row number on canvas
     * @param slot $slot the slot of the appointment to write
     * @param appointment|null $appointment the appointment to write, null for an empty slot
     * @param array $fields list of fields to include
     * @param bool $includeslotfields whether fields relating to slots, rather than appointments, should be included
     * @param bool $multiple whether the row stands for several appointments; non-slot fields then read '(multiple)'
     */
    protected function write_row(
        $row,
        slot $slot,
        $appointment,
        array $fields,
        $includeslotfields = true,
        $multiple = false
    ) {
        $col = 0;
        foreach ($fields as $field) {
            if ($includeslotfields || $field->get_group() != 'slot') {
                if ($multiple && $field->get_group() != 'slot') {
                    $value = get_string('multiple', 'scheduler');
                    $numcols = $field->get_num_columns($slot->get_scheduler());
                    for ($i = 0; $i < $numcols; $i++) {
                        $this->canvas->write_string($row, $col + $i, $value);
                    }

                    $col = $col + $numcols;
                } else {
                    $numcols = $field->get_num_columns($slot->get_scheduler());
                    $values = $field->get_values($slot, $appointment);
                    $format = $field->is_wrapping() ? $this->canvas->formatwrap : null;
                    for ($i = 0; $i < $numcols; $i++) {
                        $this->canvas->write_string($row, $col + $i, $values[$i], $format);
                    }

                    $col = $col + $numcols;
                }
            }
        }
    }

    /**
     * Write a summary of slot-related data into a row
     *
     * @param int $row the row number on the canvas
     * @param slot $slot the slot to be written
     * @param array $fields the fields to include
     */
    protected function write_row_summary($row, slot $slot, array $fields) {

        $strs = [];
        $cols = 0;
        foreach ($fields as $field) {
            if ($field->get_group() == 'slot') {
                $strs[] = $field->get_value($slot, null);
            } else {
                $cols += $field->get_num_columns($slot->get_scheduler());
            }
        }

        $str = implode(' - ', $strs);
        $this->canvas->write_string($row, 0, $str, $this->canvas->formatboldit);
        // With one other column or none there is nothing to merge; no canvas accepts a range that ends before column 0.
        if ($cols > 1) {
            $this->canvas->merge_cells($row, 0, $cols - 1);
        }
    }
}
