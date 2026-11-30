# require_schedulable_students never refuses.
s~(function require_schedulable_students\(.*?\n            if \()!array_key_exists\(\(int\) \$studentid, \$found\)\) \{~$1false) \{~s;
