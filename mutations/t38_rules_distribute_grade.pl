# Grades are copied to appointments the teacher may not grade.
s~\$grade = \$this->permissions->can_edit_grade\(\$template\) && \$this->permissions->can_edit_grade\(\$appointment\);~\$grade = true;~s;
