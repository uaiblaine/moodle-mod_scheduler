# The other students of a booking out of the user's scope are shown to whoever sees the slot.
s~\n        if \(\(int\) \$app->studentid !== \$this->userid && !\$this->permissions->appointment_in_scope\(\$app\)\) \{\n            return false;\n        \}\n        \$slot = \$app->get_slot\(\);~\n        \$slot = \$app->get_slot();~s;
