# Deleting an appointment leaves the student in the generated group.
s~\n        \\mod_scheduler\\course_group_helper::remove_booked_students\(\n            \$slot,\n            \(object\) \['studentid' => \$studid, 'bookinggroupid' => \$bookinggroupid\]\n        \);~~s;
