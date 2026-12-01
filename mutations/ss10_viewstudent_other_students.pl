# The other-students tab lists every student booked into the slot.
s~foreach \(\$rules->visible_slot_appointments\(\$slot\) as \$otherappointment\) \{~foreach (\$slot->get_appointments() as \$otherappointment) {~s;
