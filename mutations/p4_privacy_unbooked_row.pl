# A slot row without an appointment is exported as an appointment.
s~\n            if \(\$row->appointmentid\) \{\n                self::export_appointment\(\$context, \$scheduler, \$user, \$row\);\n            \}~\n            self::export_appointment(\$context, \$scheduler, \$user, \$row);~s;
