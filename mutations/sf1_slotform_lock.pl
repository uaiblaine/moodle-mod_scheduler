# save_slot runs without the booking lock.
s~\\mod_scheduler\\local\\booking\:\:with_lock\(\n            \$this\-\>scheduler\,\n            fn\(\) \=\> \$this\-\>save_slot_locked\(\$slotid\, \$data\)\n        \)\;~\$this->save_slot_locked(\$slotid, \$data);~s;
