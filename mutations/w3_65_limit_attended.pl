# An attended booking counts against the limit "at a time".
s~\$this\-\>count_bookings_by_student\(\!\$unlimited \&\& \$this\-\>schedulermode \=\= \'onetime\'\)~\$this->count_bookings_by_student(false)~s;
