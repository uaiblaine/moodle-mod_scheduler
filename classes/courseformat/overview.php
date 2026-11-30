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

namespace mod_scheduler\courseformat;

use mod_scheduler\model\scheduler;
use mod_scheduler\permission\permissions_manager;
use mod_scheduler\permission\scheduler_permissions;
use core\output\action_link;
use core\output\local\properties\button;
use core\output\local\properties\text_align;
use core\url;
use core_courseformat\local\overview\overviewitem;

/**
 * Scheduler columns of the course's activity overview page.
 *
 * Users who manage all appointments see how many students (or groups) still need to book; students see whether
 * they have booked.
 *
 * @package   mod_scheduler
 * @copyright 2025 Luca Bösch <luca.boesch@bfh.ch>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overview extends \core_courseformat\activityoverviewbase {
    /** @var scheduler $scheduler the scheduler instance. */
    private scheduler $scheduler;

    /**
     * Constructor.
     *
     * @param \cm_info $cm the course module instance.
     * @param \core\output\renderer_helper $rendererhelper the renderer helper.
     */
    public function __construct(
        \cm_info $cm,
        /** @var \core\output\renderer_helper $rendererhelper the renderer helper */
        protected readonly \core\output\renderer_helper $rendererhelper,
    ) {
        global $CFG;
        require_once($CFG->dirroot . '/mod/scheduler/locallib.php');
        parent::__construct($cm);
        $this->scheduler = \mod_scheduler\model\scheduler::load_by_coursemodule_id($cm->id);
    }

    #[\Override]
    public function get_actions_overview(): ?overviewitem {
        $url = new url(
            '/mod/scheduler/view.php',
            ['id' => $this->cm->id],
        );

        $text = get_string('view');

        if (
            class_exists(button::class) &&
            (new \ReflectionClass(button::class))->hasConstant('BODY_OUTLINE')
        ) {
            $bodyoutline = button::BODY_OUTLINE;
            $buttonclass = $bodyoutline->classes();
        } else {
            $buttonclass = "btn btn-outline-secondary";
        }

        $content = new action_link($url, $text, null, ['class' => $buttonclass]);
        return new overviewitem(get_string('actions'), $text, $content, text_align::CENTER);
    }

    #[\Override]
    public function get_extra_overview_items(): array {
        return [
            'openappointments' => $this->get_extra_open_appointments_overview(),
            'appointmentstatus' => $this->get_extra_appointment_status_overview(),
        ];
    }

    /**
     * Count the students (or groups, with group scheduling) who still need to book, out of all who may book.
     *
     * @return overviewitem|null An overview item, or null if the user cannot manage all appointments.
     */
    private function get_extra_open_appointments_overview(): ?overviewitem {
        global $USER;

        if (!permissions_manager::holds('mod/scheduler:manageallappointments', $this->cm->context, (int) $USER->id)) {
            return null;
        }

        if (
            class_exists(button::class) &&
            (new \ReflectionClass(button::class))->hasConstant('BODY_OUTLINE')
        ) {
            $bodyoutline = button::BODY_OUTLINE;
            $buttonclass = $bodyoutline->classes();
        } else {
            $buttonclass = "btn btn-outline-secondary";
        }

        // In separate groups without accessallgroups, only the students and groups of the user's own groups count.
        $permissions = new scheduler_permissions($this->cm->context, (int) $USER->id);
        $restriction = $permissions->get_group_restriction();

        $groupscheduling = $this->scheduler->is_group_scheduling_enabled();
        if (!$groupscheduling) {
            $groups = $restriction ?? '';
            $openappointments = $this->scheduler->get_students_for_scheduling($groups);
            // With no available students at all, get_students_for_scheduling() returns the int 0 instead of an array.
            if (is_array($openappointments)) {
                $openappointments = count($openappointments);
            }
            $total = count($this->scheduler->get_available_students($groups));

            $content = new action_link(
                url: new url(
                    '/mod/scheduler/view.php',
                    [
                        'id' => $this->cm->id,
                        'what' => 'view',
                        'scope' => 'activity',
                        'subpage' => 'allappointments',
                    ]
                ),
                text: get_string(
                    'count_of_total',
                    'core',
                    ['count' => $openappointments, 'total' => $total]
                ),
                attributes: ['class' => $buttonclass],
            );
        } else {
            $ingroups = fn(array $groups) => $restriction === null
                ? $groups
                : array_intersect_key($groups, array_flip($restriction));
            $openappointments = count($ingroups($this->scheduler->get_groups_for_scheduling()));
            $total = count($ingroups($this->scheduler->get_available_groups()));

            $content = new action_link(
                url: new url(
                    '/mod/scheduler/view.php',
                    [
                        'id' => $this->cm->id,
                        'what' => 'view',
                        'scope' => 'activity',
                        'subpage' => 'allappointments',
                    ]
                ),
                text: get_string(
                    'count_of_total_groups',
                    'scheduler',
                    ['count' => $openappointments, 'total' => $total]
                ),
                attributes: ['class' => $buttonclass],
            );
        }

        return new overviewitem(
            name: get_string('needmakeappointment', 'scheduler'),
            value: $openappointments,
            content: $content,
            textalign: text_align::CENTER,
        );
    }

    /**
     * Retrieves the appointment status overview for the current user.
     *
     * @return overviewitem|null The overview item, or null unless the user can book (mod/scheduler:appoint) and cannot
     *         manage the scheduler, both without the admin override.
     */
    private function get_extra_appointment_status_overview(): ?overviewitem {
        global $USER;

        $userid = (int) $USER->id;
        $canappoint = permissions_manager::holds('mod/scheduler:appoint', $this->context, $userid)
            && has_capability('mod/scheduler:appoint', $this->context, $USER, false);
        $canmanage = permissions_manager::holds('mod/scheduler:manage', $this->context, $userid)
            && has_capability('mod/scheduler:manage', $this->context, $USER, false);
        if (!$canappoint || $canmanage) {
            return null;
        }

        $userappointment = $this->scheduler->get_appointments_for_student($USER->id);

        if (!empty($userappointment)) {
            $appointmentstatus = get_string('appointmentstatus_appointed', 'scheduler');
        } else {
            $appointmentstatus = get_string('appointmentstatus_unappointed', 'scheduler');
        }

        return new overviewitem(
            name: get_string('appointmentstatus', 'scheduler'),
            value: $appointmentstatus,
            content: $appointmentstatus,
        );
    }
}
