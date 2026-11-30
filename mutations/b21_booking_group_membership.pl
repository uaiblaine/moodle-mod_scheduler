# Group booking accepts a group the booker is not in.
s~\n            if \(!array_key_exists\(\$groupid, \$mygroups\)\) \{\n                throw new \\moodle_exception\('nopermissions', 'error', '', get_string\('bookaslot', 'scheduler'\)\);\n            \}\n~\n~s;
