# manageallappointments edits another teacher's slot that holds a booking out of the user's scope.
s~return \$this->all_appointments_in_scope\(\$slot\);~return true;~s;
