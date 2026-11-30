# Accept a group of another course.
s{if \(!\$group \|\| \(int\) \$group->courseid !== \(int\) \$scheduler->get_courseid\(\)\)}{if (!\$group)}s;
