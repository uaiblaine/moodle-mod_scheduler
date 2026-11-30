# revokeall runs without the booking lock.
s~booking::with_lock\(\n\s+\$scheduler,\n\s+(function \(\) use \(\$scheduler, \$permissions, \$slotid\) \{.*?\n                \})\n            \);~($1)();~s;
