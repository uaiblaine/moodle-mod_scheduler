# A row needs no capability in its own activity.
s~if \(!permissions_manager::holds_any\(\$capabilities, \$activity->context, \$viewerid\)\) \{~if (false) \{~s;
