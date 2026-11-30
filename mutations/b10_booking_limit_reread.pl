# Drop the max-bookings re-read under the lock.
s~\n        if \(\$bookinglimit == 0\) \{~\n        if (false) {~s;
