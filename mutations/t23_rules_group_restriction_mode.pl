# get_group_restriction never restricts (separate groups ignored).
s~if \(\n            groups_get_activity_groupmode\(\$cm\) != SEPARATEGROUPS\n            \|\| self::holds\('moodle/site:accessallgroups', \$this->context, \(int\) \$this->userid\)\n        \) \{~if (true) {~s;
