# The teacher note of a booking out of the user's scope is shown to whoever sees the slot.
s~\n        if \(!\$this->permissions->appointment_in_scope\(\$app\)\) \{\n            return false;\n        \}\n        return \$this->permissions->teacher_can_see_slot\(\$app->get_slot\(\)\);~\n        return \$this->permissions->teacher_can_see_slot(\$app->get_slot());~s;
