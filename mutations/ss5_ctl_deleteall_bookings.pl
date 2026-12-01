# deleteall deletes a slot that holds a booking out of the user's scope.
s~\n            \$slots = array_filter\(\$slots, fn\(\$slot\) => \$permissions->all_appointments_in_scope\(\$slot\)\);~~s;
