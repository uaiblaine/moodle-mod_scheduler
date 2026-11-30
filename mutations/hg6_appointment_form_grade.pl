# The appointment form shows the grade to anyone who cannot edit it.
s~\} else if \(\$scheduler->can_view_grade_of\(\(int\) \$this->appointment->studentid, \(int\) \$USER->id\)\) \{~} else {~s;
