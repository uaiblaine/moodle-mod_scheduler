# Saving an appointment runs without the booking lock.
s~\\mod_scheduler\\local\\booking::with_lock\(\$appointment->get_scheduler\(\), function \(\) use \(\$formdata, \$appointment\) \{\n            \$this->save_appointment_data_locked\(\$formdata, \$appointment\);\n        \}\);~\$this->save_appointment_data_locked(\$formdata, \$appointment);~s;
