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
 * The file areas stored per appointment.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler\local;

/**
 * The file areas stored per appointment (itemid = scheduler_appointment.id), and their cleanup.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appointment_files {
    /**
     * @var string[] every file area whose itemid is an appointment id; the student note editor stores no files.
     * Keep in step with the backup step's annotate_files() calls and the privacy export.
     */
    const AREAS = ['appointmentnote', 'teachernote', 'studentfiles'];

    /**
     * Delete the files of one appointment.
     *
     * @param int $contextid the activity's context
     * @param int $appointmentid
     */
    public static function delete_for_appointment(int $contextid, int $appointmentid): void {
        $fs = get_file_storage();
        foreach (self::AREAS as $area) {
            $fs->delete_area_files($contextid, 'mod_scheduler', $area, $appointmentid);
        }
    }

    /**
     * Delete appointment files whose appointment no longer exists in the activity of the file's context.
     *
     * One query finds the orphan (context, area, item) triples across the site; each is then deleted through the
     * file API.
     *
     * @param callable|null $tick called after each deleted triple, so that an upgrade can extend its time limit
     * @return int the number of (context, area, item) triples deleted
     */
    public static function delete_orphans(?callable $tick = null): int {
        global $DB;

        $moduleid = (int) $DB->get_field('modules', 'id', ['name' => 'scheduler'], MUST_EXIST);
        [$areasql, $params] = $DB->get_in_or_equal(self::AREAS, SQL_PARAMS_NAMED, 'area');
        $params += [
            'component' => 'mod_scheduler',
            'moduleid' => $moduleid,
            'contextlevel' => CONTEXT_MODULE,
        ];

        $sql = "SELECT DISTINCT f.contextid, f.filearea, f.itemid
                  FROM {files} f
             LEFT JOIN {scheduler_appointment} a ON a.id = f.itemid
             LEFT JOIN {scheduler_slots} s ON s.id = a.slotid
             LEFT JOIN {course_modules} cm ON cm.instance = s.schedulerid AND cm.module = :moduleid
             LEFT JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE f.component = :component
                   AND f.filearea $areasql
                   AND (ctx.id IS NULL OR ctx.id <> f.contextid)";

        // Read first, then delete: the deletions write the table the query reads.
        $orphans = [];
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $orphan) {
            $orphans[] = [(int) $orphan->contextid, $orphan->filearea, (int) $orphan->itemid];
        }

        $rs->close();

        $fs = get_file_storage();
        foreach ($orphans as [$contextid, $area, $itemid]) {
            $fs->delete_area_files($contextid, 'mod_scheduler', $area, $itemid);
            if ($tick) {
                $tick();
            }
        }

        return count($orphans);
    }
}
