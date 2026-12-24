# "Myself" cancels an appointment of the booking of a group.
s~if \(\$appointment \&\& self\:\:is_booked_for\(\$scheduler\, \$appointment\, 0\)\) \{~if (\$appointment) {~s;
