# doaddsession takes the posted teacher as it is.
s~\$data->teacherid = \$rules->resolve_slot_teacher\(\$data->teacherid \?\? 0\);~\$data->teacherid = (int) (\$data->teacherid ?? 0);~s;
