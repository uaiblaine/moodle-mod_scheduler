# pluginfile resolves a file without scheduler_can_read_file.
s~\n    if \(!scheduler_can_read_file\(\$scheduler, \(string\) \$filearea, \$entryid, \(int\) \$USER->id\)\) \{\n        return null;\n    \}\n~\n~s;
