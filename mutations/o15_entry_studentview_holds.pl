# The student view reads the viewslots capability directly.
s~permissions_manager::require_holds\('mod/scheduler:viewslots', \$context, \(int\) \$USER->id\);~require_capability('mod/scheduler:viewslots', \$context);~s;
