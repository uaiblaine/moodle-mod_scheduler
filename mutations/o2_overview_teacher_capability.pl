# Anyone may read another teacher's rows.
s~if \(!permissions_manager::holds\('mod/scheduler:canseeotherteachersbooking', \$context, \(int\) \$USER->id\)\) \{~if (false) \{~s;
