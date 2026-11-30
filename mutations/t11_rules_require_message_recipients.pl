# A posted recipient outside the schedulable students is accepted.
s~if \(!array_key_exists\(\$id, \$students\)\) \{\n                throw new \\moodle_exception\('invaliduser', 'error'\);\n            \}\n            \$result\[\$id\] = \$students\[\$id\];~\$result[\$id] = \$students[\$id] ?? (object) ['id' => \$id, 'lastname' => '', 'firstname' => ''];~s;
