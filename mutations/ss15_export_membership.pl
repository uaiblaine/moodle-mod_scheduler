# The export keeps every student of the page, whatever their group.
s~\$this->studfilter = \\mod_scheduler\\local\\teacher\\rules::filter_users_in_groups\(\$studentids, \$this->groupfilter\);~\$this->studfilter = \$studentids;~s;
