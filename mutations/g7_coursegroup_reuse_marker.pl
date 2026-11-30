# scheduler_create_coursegroup adopts any existing group of the course.
s~if \(\\mod_scheduler\\course_group_helper::is_generated_group\(\$groupid, \(int\) \$scheduler->course\)\) \{~if (\$groupid && \$DB->record_exists('groups', ['id' => \$groupid, 'courseid' => \$scheduler->course])) \{~s;
