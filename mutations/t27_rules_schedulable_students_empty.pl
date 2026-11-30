# A teacher with no group still gets the activity's students: the empty restriction is read as no filter.
# Only dropping the early return is equivalent (get_available_students([]) finds nobody), so the loop
# also turns the empty list into 0, "every group".
s~(function get_schedulable_students\(.*?\n        )if \(\$groupids === \[\]\) \{\n            return \$this->students;\n        \}\n        foreach \(\$this->scheduler->get_available_students\(\$groupids \?\? 0\)~${1}foreach (\$this->scheduler->get_available_students(\$groupids ?: 0)~s;
