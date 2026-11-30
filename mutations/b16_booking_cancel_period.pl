# cancel() ignores the bookable period.
s~\n        if \(!\$slot->is_in_bookable_period\(\)\) \{\n            throw new \\moodle_exception\('nopermissions', 'error', '', get_string\('cancelbooking', 'scheduler'\)\);\n        \}\n~\n~s;
