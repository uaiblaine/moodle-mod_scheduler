# The student's own booking loses its other-students tab with a teacher outside their groups.
s~if \(\(int\) \$app->studentid !== \$this->userid && !\$this->permissions->appointment_in_scope\(\$app\)\) \{~if (!\$this->permissions->appointment_in_scope(\$app)) {~s;
