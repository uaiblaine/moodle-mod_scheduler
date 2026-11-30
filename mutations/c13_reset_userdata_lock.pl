# Course reset removes appointments and slots without the booking lock.
s~\\mod_scheduler\\local\\booking::with_lock\(\$scheduler, (function \(\) use \(\$scheduler, \$data\) \{.*?\n            \})\);~($1)();~s;
