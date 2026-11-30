# scheduler_can_read_file no longer needs one of the file capabilities (held, lapse-aware).
s~\n    if \(!\\mod_scheduler\\permission\\permissions_manager::holds_any\(scheduler_file_capabilities\(\), \$context, \$userid\)\) \{\n        return false;\n    \}\n~\n~s;
