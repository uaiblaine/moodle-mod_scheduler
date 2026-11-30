# cancel() cancels an attended appointment.
s~\n            if \(\$appointment->is_attended\(\)\) \{\n                throw new \\moodle_exception\('nopermissions', 'error', '', get_string\('cancelbooking', 'scheduler'\)\);\n            \}\n~\n~s;
