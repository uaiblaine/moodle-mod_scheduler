# A user who may see only their own slots gets every teacher's statistics.
s~\$this->teacherid = \$permissions->can_see_all_slots\(\) \? null : \$userid;~\$this->teacherid = null;~s;
