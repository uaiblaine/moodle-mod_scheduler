# A conflicting slot is resolved by deletion although force-when-overlap is off.
s~\$rules->resolve_conflicts\(\$conflicts, \(bool\) \$data->forcewhenoverlap\)~\$rules->resolve_conflicts(\$conflicts, true)~s;
