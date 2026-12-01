# The teacher view's slot list names every student booked into a slot.
s~foreach \(\$rules->visible_slot_appointments\(\$slot\) as \$app\) \{~foreach (\$slot->get_appointments() as \$app) {~s;
