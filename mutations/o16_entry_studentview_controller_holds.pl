# The booking form action reads the appoint capability directly.
s~permissions_manager::require_holds\('mod/scheduler:appoint', \$context, \(int\) \$USER->id\);~require_capability('mod/scheduler:appoint', \$context);~s;
