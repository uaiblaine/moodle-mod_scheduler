# The student screen shows the student's grades whenever the scheduler is graded.
s~\$showowngrades = \$scheduler->can_view_grade_of\(\(int\) \$USER->id, \(int\) \$USER->id\);~\$showowngrades = \$scheduler->uses_grades();~s;
