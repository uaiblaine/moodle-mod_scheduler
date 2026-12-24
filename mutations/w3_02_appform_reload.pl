# The appointment form writes the appointment loaded before the lock.
s~\$this\-\>save_appointment_data_locked\(\$formdata\, \$current\)\;~\$this->save_appointment_data_locked(\$formdata, \$appointment);~s;
