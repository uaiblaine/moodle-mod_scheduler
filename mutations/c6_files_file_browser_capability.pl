# The file browser falls back to the plain has_any_capability (a lapsed enrolment still lists).
s~if \(!\\mod_scheduler\\permission\\permissions_manager::holds_any\(scheduler_file_capabilities\(\), \$context, \(int\) \$USER->id\)\) \{~if (!has_any_capability(scheduler_file_capabilities(), \$context)) {~s;
