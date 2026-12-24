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
 * Shows a sortable list of the appointments in a teacher's slots, in this scheduler, this course or the whole site.
 *
 * Included by view.php for teachers, which sets up $scheduler, $context, $permissions and $output.
 *
 * @package    mod_scheduler
 * @copyright  2015 Henning Bostelmann and others (see README.txt)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_scheduler\permission\permissions_manager;
use mod_scheduler\local\teacher\overview;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/tablelib.php');

$PAGE->set_docs_path('mod/scheduler/datelist');

$scope = overview::resolve_scope($context, optional_param('scope', 'activity', PARAM_ALPHA));
$teacherid = overview::resolve_teacherid($context, optional_param('teacherid', 0, PARAM_INT));
$canseeothers = permissions_manager::holds('mod/scheduler:canseeotherteachersbooking', $context, (int) $USER->id);

$taburl = new moodle_url(
    '/mod/scheduler/view.php',
    ['id' => $scheduler->cmid, 'what' => 'datelist', 'scope' => $scope, 'teacherid' => $teacherid]
);
$returnurl = new moodle_url('/mod/scheduler/view.php', ['id' => $scheduler->cmid]);

$PAGE->set_url($taburl);

echo $output->header();

// Print top tabs.

echo $output->teacherview_tabs($scheduler, $permissions, $taburl, 'datelist');


// Find active group in case that group mode is in use.
$currentgroupid = 0;
$groupmode = groups_get_activity_groupmode($scheduler->cm);
if ($groupmode) {
    $currentgroupid = groups_get_activity_group($scheduler->cm, true);

    echo html_writer::start_div('dropdownmenu');
    groups_print_activity_menu($scheduler->cm, $taburl);
    echo html_writer::end_div();
}

$scopemenukey = 'scopemenuself';
if ($canseeothers) {
    // Only the teachers whose slots the viewer may see (in separate groups, those of the viewer's groups).
    $teachers = \mod_scheduler\local\teacher\rules::for_current_user($scheduler)->teachers_in_scope(
        $scheduler->get_available_teachers((int) $currentgroupid)
    );
    $teachermenu = [];
    foreach ($teachers as $teacher) {
        $teachermenu[$teacher->id] = fullname($teacher);
    }

    $select = $output->single_select(
        $taburl,
        'teacherid',
        $teachermenu,
        $teacherid,
        [0 => get_string('myself', 'scheduler')],
        'teacheridform'
    );
    echo html_writer::div(get_string('teachersmenu', 'scheduler', $select), 'dropdownmenu');
    $scopemenukey = 'scopemenu';
}

if (permissions_manager::holds('mod/scheduler:seeoverviewoutsideactivity', $context, (int) $USER->id)) {
    $scopemenu = ['activity' => get_string('thisscheduler', 'scheduler'),
                    'course' => get_string('thiscourse', 'scheduler'),
                    'site' => get_string('thissite', 'scheduler'), ];
    $select = $output->single_select($taburl, 'scope', $scopemenu, $scope, null, 'scopeform');
    echo html_writer::div(get_string($scopemenukey, 'scheduler', $select), 'dropdownmenu');
}

// Getting date list.

$limit = 30;

$coursestr = get_string('course', 'scheduler');
$schedulerstr = get_string('scheduler', 'scheduler');
$whenstr = get_string('when', 'scheduler');
$wherestr = get_string('where', 'scheduler');
$whostr = get_string('who', 'scheduler');
$wherefromstr = get_string('department', 'scheduler');
$whatstr = get_string('what', 'scheduler');
$whatresultedstr = get_string('whatresulted', 'scheduler');
$whathappenedstr = get_string('whathappened', 'scheduler');

$tablecolumns = ['courseshort', 'schedulerid', 'starttime', 'appointmentlocation',
                      'studentfullname', 'studentdepartment', 'notes', 'grade', 'appointmentnote', ];
$tableheaders = [$coursestr, $schedulerstr, $whenstr, $wherestr,
                      $whostr, $wherefromstr, $whatstr, $whatresultedstr, $whathappenedstr, ];

$table = new flexible_table('mod-scheduler-datelist');
$table->define_columns($tablecolumns);
$table->define_headers($tableheaders);

$table->define_baseurl($taburl);

$table->sortable(true, 'starttime'); // Sorted by date by default.
$table->no_sorting('notes');
$table->no_sorting('appointmentnote');
$table->collapsible(true);      // Allow column hiding.
$table->initialbars(false);

$table->column_suppress('courseshort');
$table->column_suppress('schedulerid');
$table->column_suppress('starttime');
$table->column_suppress('studentfullname');
$table->column_suppress('notes');

$table->set_attribute('id', 'dates');
$table->set_attribute('class', 'datelist');

$table->column_class('course', 'datelist_course');
$table->column_class('scheduler', 'datelist_scheduler');

$table->setup();

// The rows are filtered by access and groups after the query, so the page is cut from the filtered list.
$results = overview::get_rows($scheduler, $scope, $teacherid, $table->get_sql_sort(), (int) $USER->id, (int) $currentgroupid);
$numrecords = count($results);

if ($numrecords) {
    $table->pagesize($limit, $numrecords);
    $results = array_slice($results, $table->get_page_start(), $table->get_page_size(), true);

    foreach ($results as $id => $row) {
        $courseurl = new moodle_url('/course/view.php', ['id' => $row->courseid]);
        $coursedata = html_writer::link($courseurl, format_string($row->courseshort, true, ['context' => $row->context]));
        $schedulerurl = new moodle_url('/mod/scheduler/view.php', ['a' => $row->schedulerid]);
        $schedulerdata = html_writer::link($schedulerurl, format_string($row->name, true, ['context' => $row->context]));
        $a = mod_scheduler_renderer::slotdatetime($row->starttime, $row->duration);
        $whendata = get_string('slotdatetime', 'scheduler', $a);
        $whourl = new moodle_url(
            '/mod/scheduler/view.php',
            ['what' => 'viewstudent', 'a' => $row->schedulerid, 'appointmentid' => $row->id]
        );
        $whodata = html_writer::link($whourl, s($row->studentfullname));
        $whatdata = $output->format_notes($row->notes, $row->notesformat, $row->context, 'slotnote', $row->sid);
        // Another activity's rule per row; a grade the viewer may not see leaves the cell empty, not "No grade".
        $gradedata = $row->showgrade ? $output->format_grade($row->scale, $row->grade) : '';

        $dataset = [
                        $coursedata,
                        $schedulerdata,
                        $whendata,
                        format_string($row->appointmentlocation, true, ['context' => $row->context]),
                        $whodata,
                        $row->departmentdisplay,
                        $whatdata,
                        $gradedata,
                        $output->format_appointment_notes($row->scheduler, $row), ];
        $table->add_data($dataset);
    }

    $table->print_html();
    echo $output->continue_button($returnurl);
} else {
    notice(get_string('noresults', 'scheduler'), $returnurl);
}

echo $output->footer();
