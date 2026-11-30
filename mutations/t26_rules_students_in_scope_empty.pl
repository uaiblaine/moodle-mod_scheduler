# A teacher with no visible group sees every student.
s~(function get_students_in_scope\(.*?\n        )if \(\$groupids === \[\]\) \{\n            return \[\];\n        \}\n~$1~s;
