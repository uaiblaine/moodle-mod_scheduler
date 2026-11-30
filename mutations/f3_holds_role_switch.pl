# A role switch in a lapsed course is no longer honoured (the system grant answers instead).
s~\n        if \(\$userid === \(int\) \$USER->id && is_role_switched\(\(int\) \$coursecontext->instanceid\)\) \{\n            return false;\n        \}\n~\n~s;
