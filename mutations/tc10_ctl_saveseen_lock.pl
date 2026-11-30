# saveseen runs without the booking lock.
s~booking::with_lock\(\$scheduler, (function \(\) use \(\$scheduler, \$permissions, \$slotid, \$seen\) \{.*?\n            \})\);~($1)();~s;
