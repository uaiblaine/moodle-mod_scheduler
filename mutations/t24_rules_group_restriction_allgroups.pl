# A holder of accessallgroups is restricted like anyone else.
s~groups_get_activity_groupmode\(\$cm\) != SEPARATEGROUPS\n            \|\| self::holds\('moodle/site:accessallgroups', \$this->context, \(int\) \$this->userid\)\n~groups_get_activity_groupmode(\$cm) != SEPARATEGROUPS\n~s;
