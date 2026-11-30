# The date list offers every available teacher.
s~\$teachers = \\mod_scheduler\\local\\teacher\\rules::for_current_user\(\$scheduler\)->teachers_in_scope\(\n        (\$scheduler->get_available_teachers\(\(int\) \$currentgroupid\))\n    \);~\$teachers = $1;~s;
