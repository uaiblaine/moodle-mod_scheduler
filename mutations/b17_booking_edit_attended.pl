# Editing an attended booking is allowed.
s~\n            \|\| !\$slot->is_in_bookable_period\(\)\n            \|\| \$appointment->is_attended\(\)\n~\n            || !\$slot->is_in_bookable_period()\n~s;
