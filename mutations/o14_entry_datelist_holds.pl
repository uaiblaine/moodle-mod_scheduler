# The date list reads the capability directly (lapsed enrolment passes).
s~permissions_manager::holds\('mod/scheduler:canseeotherteachersbooking', \$context, \(int\) \$USER->id\)~has_capability('mod/scheduler:canseeotherteachersbooking', \$context)~s;
