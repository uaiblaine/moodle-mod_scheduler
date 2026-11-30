# ajax saveseen writes the attended flag without the lock.
s~\\mod_scheduler\\local\\booking::with_lock\(\$scheduler, (function \(\) use \(\$scheduler, \$permissions, \$appid, \$newseen\) \{.*?\n        \})\);~($1)();~s;
