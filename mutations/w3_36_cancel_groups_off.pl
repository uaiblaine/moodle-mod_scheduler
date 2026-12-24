# With group booking off nobody can cancel a booking made for a group.
s~ \|\| \!\$scheduler\-\>is_group_scheduling_enabled\(\)\;~;~s;
