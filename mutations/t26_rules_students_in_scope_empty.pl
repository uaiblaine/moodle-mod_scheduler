# A teacher with no visible group sees every student: the empty restriction is read as no filter.
# Only dropping the early return is equivalent (get_available_students([]) finds nobody), so the call
# also turns the empty list into 0, "every group".
s~(function get_students_in_scope\(.*?\n        )if \(\$groupids === \[\]\) \{\n            return \[\];\n        \}\n        return \$this->scheduler->get_available_students\(\$groupids \?\? 0\);~${1}return \$this->scheduler->get_available_students(\$groupids ?: 0);~s;
