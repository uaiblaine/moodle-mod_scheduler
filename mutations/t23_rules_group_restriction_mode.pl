# get_group_restriction never restricts (separate groups ignored).
s~if \(groups_get_activity_groupmode\(\$cm\) != SEPARATEGROUPS \|\| \$this->has\('moodle/site:accessallgroups'\)\) \{~if (true) \{~s;
