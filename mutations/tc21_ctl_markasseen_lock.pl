# markasseennow runs without the booking lock.
s~booking::with_lock\(\$scheduler, (function \(\) use \(\$scheduler, \$studentid\) \{.*?\n            \})\);~($1)();~s;
