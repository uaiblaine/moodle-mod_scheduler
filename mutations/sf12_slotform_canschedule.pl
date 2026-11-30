# The teacher picker reads the capability directly.
s~\$canschedule = permissions_manager::holds\('mod/scheduler:canscheduletootherteachers', \$context, \(int\) \$USER->id\);~\$canschedule = has_capability('mod/scheduler:canscheduletootherteachers', \$context);~s;
