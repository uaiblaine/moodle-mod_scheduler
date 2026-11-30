# remove_booked_students removes a member from any group the slot names.
s~if \(!self::is_generated_group\(\(int\) \$groupid, \(int\) \$scheduler->course\)\) \{~if (!\$groupid \|\| !\$DB->record_exists('groups', ['id' => \$groupid, 'courseid' => \$scheduler->course])) \{~s;
