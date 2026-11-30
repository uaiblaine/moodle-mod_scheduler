# Deleting slots runs without the booking lock.
s~booking::with_lock\(reset\(\$slots\)->get_scheduler\(\), (function \(\) use \(\$slots, \$action\) \{.*?\n        \})\);~($1)();~s;
