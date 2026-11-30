# The maximum grade compares the whole grade record again.
s~\(@\$gradesums\[\$grade->studentid\]->max < \$grade->grade\)~(@\$gradesums[\$grade->studentid]->max < \$grade)~s;
