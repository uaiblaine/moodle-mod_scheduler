# The export form offers all teachers on the plain capability, not on can_see_all_slots.
s~\$permissions = new scheduler_permissions\(\$this->scheduler->get_context\(\), \(int\) \$USER->id\);\n        if \(\$permissions->can_see_all_slots\(\)\) \{~if (has_capability('mod/scheduler:canseeotherteachersbooking', \$this->scheduler->get_context())) {~s;
