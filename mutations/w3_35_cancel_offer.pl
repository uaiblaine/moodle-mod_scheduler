# "Cancel booking" is offered whoever the booking was made for.
s~if \(\$cancancel \&\& \!\\mod_scheduler\\local\\booking\:\:is_booked_for\(\$scheduler\, \$appointment\, \$appointgroup\)\) \{~if (false) {~s;
