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
 * The rule of a slot's meeting link.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_scheduler\local;

/**
 * The one rule of a slot's meeting link: the slot form, the restore, the upgrade cleanup and every link the
 * renderer builds call {@see clean()}.
 *
 * @package    mod_scheduler
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class meeting_url {
    /** @var int the longest link accepted, in characters */
    const MAX_LENGTH = 2048;

    /**
     * The link, trimmed, when it is an absolute http(s) address with a host that PARAM_URL keeps whole and at
     * most {@see MAX_LENGTH} characters long; '' for anything else (javascript:, data:, relative, other schemes).
     *
     * @param string $url
     * @return string
     */
    public static function clean(string $url): string {
        $url = trim($url);
        if (
            $url === '' ||
            \core_text::strlen($url) > self::MAX_LENGTH ||
            !preg_match('~^https?://~i', $url) ||
            clean_param($url, PARAM_URL) !== $url ||
            (string) parse_url($url, PHP_URL_HOST) === ''
        ) {
            return '';
        }

        return $url;
    }

    /**
     * Rewrite every stored meeting link through {@see clean()}: a link the rule refuses is emptied.
     *
     * @param callable|null $tick called after each rewritten slot, so that an upgrade can extend its time limit
     * @return int the number of slots rewritten
     */
    public static function clean_stored(?callable $tick = null): int {
        global $DB;

        $select = $DB->sql_isnotempty('scheduler_slots', 'meetingurl', true, true);
        $changes = [];
        $rs = $DB->get_recordset_select('scheduler_slots', $select, null, 'id', 'id, meetingurl');
        foreach ($rs as $slot) {
            $clean = self::clean((string) $slot->meetingurl);
            if ($clean !== $slot->meetingurl) {
                $changes[(int) $slot->id] = $clean;
            }
        }

        $rs->close();

        foreach ($changes as $slotid => $clean) {
            $DB->set_field('scheduler_slots', 'meetingurl', $clean, ['id' => $slotid]);
            if ($tick) {
                $tick();
            }
        }

        return count($changes);
    }
}
