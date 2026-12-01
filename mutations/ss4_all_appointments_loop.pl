# Every booking of a slot counts as in the user's scope.
s~(foreach \(\$slot->get_appointments\(\) as \$app\) \{\n            )if \(!\$this->appointment_in_scope\(\$app\)\) \{~$1if (false) {~s;
