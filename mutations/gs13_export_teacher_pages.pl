# The export makes a page for every teacher.
s~\$teachers = \\mod_scheduler\\local\\teacher\\rules::for_current_user\(\$scheduler\)->teachers_in_scope\(\n                \$scheduler->get_teachers\(\)\n            \);~\$teachers = \$scheduler->get_teachers();~s;
