# revokeall removes the bookings of a slot the user may not edit.
s~                    \$permissions\-\>ensure\(\$permissions\-\>can_edit_slot\(\$slot\)\)\;\n\n                    \$removedappointments~\n                    \$removedappointments~s;
