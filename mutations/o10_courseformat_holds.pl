# The course overview reads the capability directly (a lapsed manager is counted).
s~if \(!permissions_manager::holds\('mod/scheduler:manageallappointments', \$this->cm->context, \(int\) \$USER->id\)\) \{~if (!has_capability('mod/scheduler:manageallappointments', \$this->cm->context)) \{~s;
