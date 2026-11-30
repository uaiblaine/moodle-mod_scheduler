# The group schedule screen takes any group.
s~\$result->group = \$rules->require_schedulable_group\(\$groupid\);~\$result->group = groups_get_group(\$groupid, '*', MUST_EXIST);~s;
