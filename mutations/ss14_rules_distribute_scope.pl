# "Distribute" saves a booking out of the user's scope, putting back the values loaded with the slot.
s~\n            if \(!\$this->permissions->appointment_in_scope\(\$appointment\)\) \{\n                continue;\n            \}~~s;
