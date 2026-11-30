# The file browser lists a file pluginfile would refuse.
s~\n        if \(!scheduler_can_read_file\(\$scheduler, \$filearea, \(int\) \$itemid, \(int\) \$USER->id\)\) \{\n            return null;\n        \}\n~\n~s;
