# require_schedulable_group accepts any group.
s~(function require_schedulable_group\(.*?\n        if \()!array_key_exists\(\$groupid, \$groups\)\) \{~$1false) \{~s;
