# A teacher lists every group of the grouping, not only their own.
s~\$userfilter = \$this->has\('moodle/site:accessallgroups'\) \? 0 : \$this->userid;~\$userfilter = 0;~s;
