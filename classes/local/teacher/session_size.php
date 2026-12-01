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

namespace mod_scheduler\local\teacher;

/**
 * How many slots an "add session" request would create, and the most one request may create.
 *
 * The form's validation and the action both call {@see session_size::require_within_limit()}, so a request posted
 * without the form is refused by the same rule before anything is inserted.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class session_size {
    /** @var int the most slots one request may create */
    const MAX_SLOTS = 1000;

    /**
     * Count the slots a request would create, stopping once the limit is passed.
     *
     * Mirrors the loops of scheduler_action_doaddsession(): the days of the range that match the chosen weekdays,
     * and on each day the slots of the duration (with the break) that fit between the start and end times.
     * Conflicts are not counted; they only reduce the number created.
     *
     * @param array|\stdClass $request the form's data: rangestart, rangeend, starthour, startminute, endhour,
     *        endminute, divide, duration, break and the weekday flags
     * @return int the count, or MAX_SLOTS + 1 when the request is over the limit
     */
    public static function count_slots($request): int {
        $data = (object) $request;
        $over = self::MAX_SLOTS + 1;
        $rangestart = (int) ($data->rangestart ?? 0);
        $rangeend = (int) ($data->rangeend ?? 0);
        $starthour = (int) ($data->starthour ?? 0);
        $startminute = (int) ($data->startminute ?? 0);
        $endhour = (int) ($data->endhour ?? 0);
        $endminute = (int) ($data->endminute ?? 0);
        $break = (int) ($data->break ?? 0);

        if (!empty($data->divide)) {
            $duration = (int) ($data->duration ?? 0);
        } else {
            $duration = max(1, $endhour * 60 + $endminute - $starthour * 60 - $startminute);
        }
        // A step that does not advance would never end.
        if ($duration <= 0 || $duration + $break <= 0) {
            return $over;
        }

        $fordays = 0;
        if ($rangeend > 0) {
            $fordays = ($rangeend - $rangestart) / DAYSECS;
        }
        $weekdays = [
            0 => !empty($data->sunday),
            1 => !empty($data->monday),
            2 => !empty($data->tuesday),
            3 => !empty($data->wednesday),
            4 => !empty($data->thursday),
            5 => !empty($data->friday),
            6 => !empty($data->saturday),
        ];
        if (!in_array(true, $weekdays, true)) {
            return 0;
        }
        $startfrom = $rangestart + ($starthour * 60 + $startminute) * 60;

        $count = 0;
        for ($d = 0; $d <= $fordays; $d++) {
            $eventdate = usergetdate($startfrom + ($d * DAYSECS));
            if (!$weekdays[$eventdate['wday']]) {
                continue;
            }
            $start = make_timestamp($eventdate['year'], $eventdate['mon'], $eventdate['mday'], $starthour, $startminute);
            $end = make_timestamp($eventdate['year'], $eventdate['mon'], $eventdate['mday'], $endhour, $endminute);
            // An end time before the start time is read as the next day.
            if ($start > $end) {
                $end += DAYSECS;
            }
            while ($start <= $end - $duration * 60) {
                $count++;
                if ($count > self::MAX_SLOTS) {
                    return $over;
                }
                $start += ($duration + $break) * 60;
            }
        }
        return $count;
    }

    /**
     * The error text when a request would create more than the limit, or null when it is within it.
     *
     * @param array|\stdClass $request see {@see count_slots()}
     * @return string|null
     */
    public static function error_for($request): ?string {
        $count = self::count_slots($request);
        if ($count <= self::MAX_SLOTS) {
            return null;
        }
        return get_string('toomanyslots', 'scheduler', (object) ['count' => $count, 'max' => self::MAX_SLOTS]);
    }

    /**
     * Refuse a request that would create more than the limit.
     *
     * @param array|\stdClass $request see {@see count_slots()}
     * @throws \moodle_exception toomanyslots
     */
    public static function require_within_limit($request): void {
        $count = self::count_slots($request);
        if ($count > self::MAX_SLOTS) {
            throw new \moodle_exception('toomanyslots', 'scheduler', '', (object) ['count' => $count, 'max' => self::MAX_SLOTS]);
        }
    }
}
