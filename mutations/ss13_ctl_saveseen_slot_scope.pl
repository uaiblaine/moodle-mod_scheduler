# saveseen accepts a slot out of the user's scope (skipping its bookings) instead of refusing it.
s~\n                \$permissions->ensure\(\$permissions->slot_in_scope\(\$slot\)\);~~s;
