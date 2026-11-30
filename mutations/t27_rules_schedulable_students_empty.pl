# A teacher with no group still gets the activity's students.
s~(function get_schedulable_students\(.*?\n        )if \(\$groupids === \[\]\) \{\n            return \$this->students;\n        \}\n~$1~s;
