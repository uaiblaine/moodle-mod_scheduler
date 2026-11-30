# is_slot_available_to_student no longer checks the booking period.
s{if \(!\$this->is_booking_open\(\) \|\| \(int\) \$slot->schedulerid}{if ((int) \$slot->schedulerid}s;
