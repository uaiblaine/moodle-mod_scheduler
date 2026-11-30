# save_slot runs without the booking lock.
s~return \\mod_scheduler\\local\\booking::with_lock\(\$this->scheduler, function \(\) use \(\$slotid, \$data\) \{\n            return \$this->save_slot_locked\(\$slotid, \$data\);\n        \}\);~return \$this->save_slot_locked(\$slotid, \$data);~s;
