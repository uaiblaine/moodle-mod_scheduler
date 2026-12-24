# deleteallunused tells about the empty slots of teachers outside the user's groups.
s~return array_filter\(\n                \$scheduler\-\>get_slots_without_appointment\(\)\,\n                fn\(\$slot\) \=\> \$permissions\-\>slot_in_scope\(\$slot\)\n            \)\;~return \$scheduler->get_slots_without_appointment();~s;
