# The form's conflict check uses the posted teacher unresolved.
s~\$teacherid = \$rules->resolve_slot_teacher\(\$data\['teacherid'\] \?\? 0, \$existing\);~\$teacherid = (int) (\$data['teacherid'] ?? 0);~s;
