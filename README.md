moodle-mod_scheduler
====================


[![Latest Release](https://img.shields.io/github/v/release/learnweb/moodle-mod_scheduler?sort=semver&color=orange)](https://github.com/learnweb/moodle-mod_scheduler/releases)
[![Moodle plugin CI](https://github.com/learnweb/moodle-mod_scheduler/actions/workflows/moodle-plugin-ci.yml/badge.svg)](https://github.com/learnweb/moodle-mod_scheduler/actions/workflows/moodle-plugin-ci.yml)

Appointment 
Scheduler for Moodle

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 3 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details:

http://www.gnu.org/copyleft/gpl.html


Description
-----------

The Scheduler module helps you to schedule appointments with your students. 
Teachers specify time slots for meetings, students then choose one of them on Moodle.
Teacher in turn can record the outcome of the meeting - and optionally a grade - 
within the scheduler.

For further information, please see:
    https://docs.moodle.org/en/Scheduler_module

(Note that the information there may refer to a previous version of the module.)


Installation instructions
-------------------------

Place the code of the module into the mod/scheduler directory of your Moodle
directory root. That is, the present file should be located at:
mod/scheduler/README.txt

For further installation instructions please see:
    https://docs.moodle.org/en/Installing_contributed_modules_or_plugins

This module is intended for Moodle 3.7 and above.


Authors
-------

Current maintainer:
 Henning Bostelmann, University of York <henning.bostelmann@york.ac.uk>

Based on previous work by:

* Gustav Delius <gustav.delius@york.ac.uk> (until Moodle 1.7)
* Valery Fremaux <valery.fremaux@club-internet.fr> (Moodle 1.8 - Moodle 1.9)

With further contributions taken from:

* Vivek Arora (independent migration of the module to 2.0)
* Andriy Semenets (Russian and Ukrainian localization)
* Gaël Mifsud (French localization)
* Various authors of the core Moodle code


Release notes
-------------

### Version 4.0

Intended for Moodle 4.0 and later. 

This release has no major new features, but only adaptions to API changes
in Moodle 4.x, along with bugfixes.

### Version 3.7

#### New features / improvements:

Basic support for the completion API (completion on grade)

#### Feature changes:

The permissions / capabilities on the teacher side have been altered.
In particular, teachers now strictly need the capability 
'canseeotherteachersbooking' (or 'manageallappointments') in order to see 
the "All appointments" tab.
There are new capabilities 'editallgrades', 'editallnotes', and 'editallattended'
which allow users without the 'manageallappointments' capability
to edit the grades, the teacher notes, or the attended flag in all appointments 
of all teachers, in the appointment screen only. 
The configuration setting 'allteachersgrading' is no longer in use.  

### Version 3.5

Intended for Moodle 3.5 and later.

#### New features / improvements:

Support for Moodle's Privacy API.

### Version 3.3

Intended for Moodle 3.3 and later.

#### New features / improvements:

Optionally, before making an appointment, students now see a booking screen 
in which they need to enter text, upload a file, and/or solve a captcha.

Filter strings (e.g., multilang syntax) are now processed in course shortname,
course fullname, and location fields.

Export files can now include custom profile fields of students.

#### Feature changes:

For booking in groups, students now need to select explicitly which group
they are booking for, or whether they want to make an individual booking.
Individual bookings can be disabled via a global configuration setting.

For viewing student's email addresses, the capability 
moodle/site:viewuseridentity is now required.

When allowing an "unlimited" number of appointments, students will no longer
be included in reminder e-mails if they have booked at least one slot. 

#### Refactoring / API changes:

The function scheduler_get_user_fields() in customlib.php has changed 
signature. If you have customized it in an earlier version, you will want 
to edit your code.

### Version 3.1

Intended for Moodle 3.1 and later.

#### New features / improvements:

An additional "confidential note" field is supplied for appointments;
the contents can be read by teachers only.

Slot notes and appointment notes can now contain attachments.

Students can now be allowed to see existing bookings of other students.
See https://docs.moodle.org/31/en/Scheduler_Module_capabilities#Student_side

#### Feature changes:

Sending of invitations and reminders is no longer handled via a "mailto" link
but rather via a webform, using Moodle's messaging system.

The conflict detection feature (when creating new slots) has been reworked slightly.
See https://docs.moodle.org/31/en/Scheduler:_Conflicts

#### Refactoring / API changes:

All email-related features now use the Messaging API.

Appointment reminders and deletion of past unused slots are now handled via
the Scheduled Tasks API.

The new Search API is supported for the activity description only.

### Version 2.9

Intended for Moodle 2.9 and later.

#### New features / improvements:

The export screen now allows users to choose the format of the output file,
as well as the data fields to include in the export. File format may
slightly differ from previous versions.

Improved gradebook integration: Grades overridden in the gradebook will now 
show up as such in the scheduler.

Lists of students to be scheduled now take availability conditions
(groups and groupings) into account.

#### Feature changes:

The handling of "group mode" in Scheduler has changed. The feature of "booking
entire groups into a slot" is now controlled by a setting "Booking in groups" 
at the level of each scheduler. The setting "Group mode" in "Common module 
settings" is now used in line with usual Moodle conventions - setting it to,
e.g., "Separate groups" will mean that students can only book slots with 
teachers in the same group. The old "Group mode" settings are automatically
migrated to "Booking in groups" and the "Group mode" set to "None".
If you have used group scheduling in previous versions, please check your data
after migration.

The student view has been redesigned. Bookable appointments are now displayed 
in pages of 25, and student select a slot by clicking a button "Book slot"
rather then selecting with a radio button and clicking "Save choice".  
 
For using the Overview screen outside the current scheduler, e.g., for displaying
all slots of a user across the site, users will now need extra permissions;
see CONTRIB-5750 for details.

#### Refactoring / API changes:

Config settings have been migrated to the config_plugins table.

### Version 2.7

Intended for Moodle 2.7 and later. 

#### New features:

Students can now be allowed to book several slots at a time.
"Volatile slots" replaced with "guard time" - students cannot change their booking
for slots closer than this time to the current time.

#### Feature changes:

"Notes" field will now be shown to students at booking time.

#### Refactoring / API changes:

Major refactoring of teacher view (slot list), student view (booking screen),
teacher view of individual appointments, as well as of the backend.
Security enhancements (sessionid parameter now used throughout).
Adapted to changes in core API and to the new logging/event system (Event 2).

### Version 2.5

Intended for Moodle 2.5 and later. 

Module adapted to API changes Moodle core.
"Add slot" and "Edit slot" forms refactored, now based on Moodle Forms.
Language packs migrated to AMOS, removed from plugin codebase.

### Version 2.3

Intended for Moodle 2.3 and later; no major functional changes, but API adapted and minor enhancements.

### Version 2.0

No major functional changes over 1.9; bug fixes and API migration only. Requires 1.9 for database upgrades.  


Technical notes
---------------

The code of this module is rather old, some of it still predates even Moodle 1.9.
It has now largely, but not completely, been adapted to the new APIs.
The following aspects have been migrated, that is, malfunction in this respect 
should be considered a bug:

* Gradebook integration
* Moodle 2 backup
* New rich text editor and file API 
* Localization / language packs
* Logging / event system
* Scheduler tasks API
* Messaging API

The module does not use any deprecated API as of Moodle 3.3.


About this fork
---------------

This is `uaiblaine/moodle-mod_scheduler`, a fork of
[learnweb/moodle-mod_scheduler](https://github.com/learnweb/moodle-mod_scheduler). Its default
branch `MOODLE_503_STABLE` supports Moodle 5.3 only (`$plugin->supported = [503, 503]`); `main`
mirrors upstream. The version number keeps upstream's `YYYYMMDDXX` dates so that upstream merges
do not fight over `version.php`. Changes made in the fork are listed in `CHANGELOG.md`; upstream's
release notes stay in `CHANGES.md`.


Data the plugin keeps
---------------------

Database tables, all deleted with the activity or the course:

* `scheduler`: one row per Scheduler activity, with its settings.
* `scheduler_slots`: the time slots of an activity, with the teacher, location, optional meeting
  link, notes and the course group created for the slot.
* `scheduler_appointment`: one row per booking of a student into a slot, with attendance, grade,
  the appointment note, the teacher's confidential note and the student's own note. Kept until a
  teacher removes the booking or the slot, or until a privacy deletion request.

Files: the slot notes, the appointment notes and the files students upload with the booking form
are kept in the activity's file areas. Grades go to the gradebook, events to the calendar. The
task "Purge unused slots" (every five minutes) deletes every past slot that nobody booked, in
every Scheduler of the site, with its notes, calendar events and generated course group; the
task "Send reminders" emails students before their appointment, while the course and the activity are
visible to them.

Course groups: when "Create course groups automatically" is set, the activity creates a course group per slot
or booking and adds the booked students; removing a booking removes the member, and deleting a
slot deletes its group unless another slot still uses it. A generated group carries the id number
`mod_scheduler_slot_<slot id>`; clearing or changing that id number hands the group to the
teacher, and the activity no longer changes or deletes it. Groups the activity did not generate
are never changed. A group tells who booked its slot, so its visibility follows the "Member visibility"
of the slot: the whole course sees the group of a "Visible" slot, the booked students that of a slot
"Only visible to slot members" (the default), and each student only their own membership of an
"Anonymous" one, which Moodle does not let other activities use in their group mode. Teachers see
every group.

Notifications: when they are on, the teacher is told of bookings and cancellations, and a student is
told when the teacher cancels an appointment, removes them in the slot form or deletes the slot, unless
the appointment is past or marked as seen. Files students upload with a booking
are always downloaded, never shown in the browser.

The privacy provider exports and deletes the appointments, the slots a user teaches and the
files above.


Capabilities
------------

* `mod/scheduler:addinstance`: add a Scheduler activity.
* `mod/scheduler:appoint`: book a slot (students).
* `mod/scheduler:attend`: attend students, that is be the teacher of slots.
* `mod/scheduler:manage`: manage one's own slots and appointments.
* `mod/scheduler:manageallappointments`: manage the slots and appointments of every teacher.
* `mod/scheduler:canscheduletootherteachers`: schedule appointments with other teachers.
* `mod/scheduler:canseeotherteachersbooking`: see the bookings of other teachers' slots.
* `mod/scheduler:seeoverviewoutsideactivity`: see appointments outside the activity (the user
  overview).
* `mod/scheduler:editallattended`, `mod/scheduler:editallgrades`, `mod/scheduler:editallnotes`:
  edit the attendance, grade and notes of any appointment, not only one's own.
* `mod/scheduler:disengage`: deprecated, kept for existing role definitions; it grants nothing.
* `mod/scheduler:viewslots`: see the slots available for booking.
* `mod/scheduler:viewfullslots`: see slots that are already full.
* `mod/scheduler:seeotherstudentsbooking`: see the other students booked into a slot.
* `mod/scheduler:seeotherstudentsresults`: see the grades and attendance of other students in a slot.


Settings
--------

Site administration > Plugins > Activity modules > Scheduler: show email addresses in plain text,
enable group scheduling, allow individual bookings by default, the maximum length of a student
list, the maximum number of uploaded files, reveal teacher notes in privacy exports, and keep
attended appointments in the calendar. Every setting is stored as `mod_scheduler/<name>`.

The plugin has no dependencies on other plugins and calls no external service.
