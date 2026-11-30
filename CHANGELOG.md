# Changelog of the uaiblaine fork

Changes the fork carries over upstream (learnweb/moodle-mod_scheduler). Upstream's own release
notes are in `CHANGES.md`.

## Unreleased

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
