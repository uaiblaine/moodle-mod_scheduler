# forbidgroup runs without the booking lock.
s{booking::with_lock\(\$scheduler, function \(\) use \(\$scheduler, \$slotid\) \{(\s+\$slot = \$scheduler->get_slot\(\$slotid\);\s+rules::for_current_user\(\$scheduler\)->require_forbidgroup_allowed\(\$slot\);\s+\$slot->exclusivity = 1;\s+\$slot->save\(\);)\s+\}\);}{(function () use (\$scheduler, \$slotid) \{$1\n            \})();}s;
