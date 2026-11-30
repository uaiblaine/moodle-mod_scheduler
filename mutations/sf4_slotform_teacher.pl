# save_slot takes the posted teacher as it is.
s~\$teacherid = \$rules->resolve_slot_teacher\(\$data->teacherid \?\? 0, \$slotid \? \$slot : null\);~\$teacherid = (int) (\$data->teacherid ?? 0);~s;
