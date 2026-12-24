# Deleting slots runs without the booking lock.
s~booking::with_lock\(\$scheduler, (function \(\) use \(\$DB, \$scheduler, \$rules, .*?\n        \})\);~($1)();~s;
