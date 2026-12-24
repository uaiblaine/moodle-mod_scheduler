# Changelog of the uaiblaine fork

Changes the fork carries over upstream (learnweb/moodle-mod_scheduler). Upstream's own release
notes are in `CHANGES.md`.

## Unreleased

### Changed

- Version 2026122400. Second audit of the whole plugin, each fix with tests. An upgrade step corrects the
  stored data and queues one background task per activity affected:
  - Saving the appointment page with "No grade" stored the grade -1, which lowered the student's mean
    and was shown as "-1/100". It is stored as no grade; the upgrade clears the stored -1 (no real grade
    can be -1) and the gradebook of those activities is computed again. A restore of an older backup
    does both too.
  - The slot form no longer overbooks a slot or books a student twice when a student booked while the
    form was open: nothing is saved, the teacher stays on the form with what they typed and is told why.
    It also no longer ends in an error page when several students booked, or one cancelled, meanwhile.
  - "Delete unused slots" keeps a slot booked at the last moment and says so; deleting a slot takes such
    a booking with it instead of leaving a row without a slot (the upgrade deletes those rows). The
    appointment page keeps what the student wrote while the teacher had it open.
  - Students are told when a slot they booked is deleted or they are removed in the slot form, as they
    were for "Revoke"; none of the three writes to a student whose appointment is past, marked as seen, or
    whose enrolment ended. The confirmation of a deletion names the number of bookings.
  - Course groups generated for slots follow the member visibility of the slot, so the participants page
    no longer tells the whole course who booked. The group of an anonymous slot can no longer be used in
    the group mode of other activities. The upgrade changes only existing groups of anonymous slots, to
    "visible to members", which keeps them usable; a restore does the same to those of an older backup, also one
    made before 2026113001 or on a site with upstream's version, whose groups have no id number: the slot keeps
    the group, recognised by its name, instead of getting a second one at the next booking.
  - Outside the booking period students see their own appointments again. "Cancel booking" is offered for
    the group or person the booking was made for, the page names the group otherwise and says when nothing
    was cancelled; with group booking turned off, each student can cancel their own appointment.
  - A group booking asks for places only for the members still to book.
  - Booking, cancelling and marking attendance write only what changed, so a slot with many students no
    longer holds the activity's lock longer the more it has.
  - A grade hidden in the gradebook is no longer shown to a viewer without "View hidden grades" in the slot
    list, the tab with the other students, the overview and the export, unless they may edit it; the
    overview is not sorted by it.
  - The "Seen" box goes back, with a message, when the server refused the change; its spinner always ends.
  - "Add repeated slots" creates every day of the range across a change of the clocks, and counts
    "display from" and reminder dates in calendar days.
  - Restore: calendar events are those of the restored slots, for every student (the upgrade repairs the
    events of earlier restores); a reminder already sent stays sent when the dates move; a booking
    grouping that is missing turns group booking off instead of opening it to every group, and an activity
    whose grouping was deleted can be duplicated.
  - A course reset moves the booking period with the start date. Deleting a course no longer leaves
    gradebook rows behind, nor stops at an activity without a course module.
  - Reminders are not sent for a hidden or closing course or activity, nor to students its restrictions
    keep out; they stay due if it opens again in time.
  - The grade item keeps the ID number of the activity. It used to be replaced by the course module id at
    every grade: a site that relied on that number must set it as the activity's ID number.
  - The Excel export grouped by slot works with slot fields alone.
  - The course overview and the teacher page count bookings in one query instead of one per student or group.
  - Accessibility: the boxes of the slot list are named, the attendance icon has a text, colours follow the
    theme's light and dark modes, and the arrow of the participant list turns.

- Version 2026121000, release v5.2-r3: upstream's v5.2-r3 merged. Its four security fixes were
  already in the fork, each stricter, so the fork's code is kept in every conflict:
  - Student lookups of the slot form's picker: the external function already checks guest access,
    the teacher's permission to edit slots and the group restriction, and refuses a group of another
    course or outside the teacher's groups.
  - Message recipients: `rules::require_message_recipients()` checks every recipient against the
    students the teacher may schedule, on the form and again before sending; the form's own session
    key check covers upstream's added `require_sesskey()`.
  - Forced downloads: every file area a user without the XSS risk writes is sent as an attachment;
    only "bookinginstructions" keeps the requested mode.
  Upstream's `scheduler_get_message_recipients()` is not taken: nothing in the fork calls it.

- Release zips and GitHub downloads now carry `lang/pt_br`, with every other language in the
  repository: many sites install straight from GitHub. The package for the Moodle plugins
  directory stays English-only and is built apart.

- Version 2026113003. Second round of the external security audit, each fix with refusal tests:
  - In separate groups, a teacher who belongs to several groups may hold students of each in one
    slot: a user without "Access all groups" who shares one group with that teacher no longer
    sees or changes the bookings of students outside their own groups (slot list, appointment
    page and its other-students tab, files, attended, grade, notes, "distribute"), and may no
    longer edit, revoke or delete such a slot. The export uses the same membership rule. On the
    student screens, the other students of a slot are listed only within the student's own groups.
  - The appointment page copies note files into a draft area only for a user who may edit the
    notes, and the slot form keeps the draft area each note editor posted.
  - The student picker of the slot form names only students the teacher may schedule, or the
    students already booked in the slot; a forged user id no longer shows the name of any account.
  - A grade hidden in the gradebook is shown to another viewer (a teacher, a parent role on the
    outline report) only when they hold "View hidden grades", as in core's own reports.
  - The attendance form posts its session key in the form body, not in its address.
  - The slot and session saves store only an http(s) meeting link and refuse an exclusivity of
    zero themselves; note editors no longer ask for trusted text; "Schedule to other teachers"
    declares a spam risk; the role name of the teacher is no longer escaped twice in mail,
    calendar events and exports.
- Version 2026113002. Fixes from an external security audit, each with refusal tests:
  - Files in the slot note, appointment note and confidential note areas are always served as
    downloads: those areas are written by non-editing teachers, whose capabilities carry no
    XSS risk, so an uploaded HTML file no longer runs on the site.
  - A message a teacher sends to students goes through Moodle's text cleaning and names the course.
  - A grade hidden in the gradebook (item, grade or "hidden until") is no longer shown to the
    student on the booking details, the slot list, the appointment page or the outline and
    complete reports.
  - In separate groups, a user without "Access all groups" reaches only the slots of teachers in
    their groups on every route that takes a slot or appointment id (appointment page, attended
    toggle, files, slot actions, delete all), as the slot list already did; the student lookup
    service, the export's group columns and teacher pages, the date list, the course overview,
    conflict details and the slot form's teacher list follow the same scope.
  - The statistics of a teacher who sees only their own slots count only their own slots; the
    group breakdown filters by the student's group.
  - "Add slots" refuses a request that would create more than 1000 slots, in the form and in the
    action, and requires a positive exclusivity when it is enabled.
  - Paging, selects and screen links no longer carry the session key.
  - A booking group is recorded only for students who are members of it; "forbid group" runs
    under the booking lock.
  - Reminders are no longer sent to students whose enrolment is suspended or has ended.
  - Group names, scale levels and the names in HTML mail bodies are escaped; the privacy export
    writes scale levels as plain text.
  - Capabilities declare their risks (personal data, data loss, spam).
  - Removed dead code: the unused `classes/manager.php` and the pre-5.0 course index listing.


- Version 2026113001 (upstream's date scheme). Security and privacy fixes from the fork's first
  audit, each with refusal tests:
  - The `mod_scheduler_studentid` web service checks the activity context, refuses guests and
    requires the slot-editing capability; `groupids` is honoured. It used to list the students of
    any scheduler to any logged-in user.
  - Booking applies the activity's group mode, the booking period and the hidden/guard rules on
    the server through one predicate shared with the slot list; a posted slot id outside them is
    refused. Booking runs under a lock and re-reads the slot's capacity and the student's limit,
    so two requests can no longer overbook a slot. An attended appointment can no longer be
    cancelled by the student.
  - Files students upload with the booking form are deleted with the appointment (cancellation,
    removal, slot deletion, reset, privacy deletion); an upgrade step removes the orphans left
    before. They are always served as downloads.
  - A course role left behind by a suspended or ended enrolment grants nothing in the activity.
  - Teacher routes check what the screen offers: the "All appointments" view needs
    `canseeotherteachersbooking`; message recipients, students, groups and the slot teacher must
    be among those the user may schedule; another teacher's slot form, appointments and
    confidential notes are refused; read-only form fields are never saved; the date list keeps
    only rows of activities and courses the viewer can still see.
  - The file browser no longer lists other users' confidential note files; slot notes follow
    slot visibility for students.
  - Deleting an appointment removes the student's calendar event and their membership of the
    generated course group; deleting a slot (also by the purge task, reset and activity deletion)
    deletes its generated course group when no other slot uses it.
  - Privacy: the export query keeps to the approved contexts; a teacher's export carries their
    slots and what they wrote, not other students' notes or files; the meeting link is declared
    and exported. Deletions go through the model, so files, events and group memberships go too.
  - Exports follow the site's identity fields; the HTML export escapes its cells.
  - In separate groups, a teacher in no group (without "Access all groups") no longer sees every
    student in the statistics, the export of everyone, the date list and "All appointments".
  - A student who also holds a teacher-side capability no longer sees the confidential teacher
    note of their own appointment; the other-students tab follows the slot's visibility.
  - Restore validates the meeting link, decodes links in instructions and notes, and skips a
    copied slot whose teacher was deleted.
  - Generated course groups carry the id number `mod_scheduler_slot_<slot id>` (an upgrade step marks
    the ones created before); the activity never changes or deletes a group without it, so a
    restore that maps a slot onto an existing group of the same name no longer deletes it.
  - Cancelling and editing a booking, and the teacher's attendance and removal writes, run under
    the same lock as booking; an attended booking can no longer be edited by the student.
  - One rule decides file access for the file browser and file serving.
  - Meeting links: one rule (absolute http or https) for the form, restore and every link on the
    page; an upgrade step empties stored values that break it.
  - The purge and reminder tasks go on when one slot or one student fails.
  - Smaller fixes found by the comment audit: scale "max" grading, slot note files of a new slot,
    export of groups and profile fields, statistics counts, the date list's paging and sort.
- Comment audit of the whole plugin (comments only).
- Moodle 5.3 only: `$plugin->requires = 2026100500`, `$plugin->supported = [503, 503]`. The version
  number keeps upstream's dates.
- CI: the MAH reusable workflow (`uaiblaine/moodle-workflows`), one job for `MOODLE_503_STABLE`,
  replaces upstream's learnweb workflow.
- Licence files `LICENSE` and `COPYING.txt`, `.gitattributes` export rules, `phpcs.xml`.
- `tests/marketplace_readiness_test.php`, and a README that names every table, capability and
  setting.
