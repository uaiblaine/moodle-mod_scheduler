# The booking details show the grade whenever the scheduler is graded.
s~\$info->showgrade = \$info->scheduler->can_view_grade_of\(\(int\) \$appointment->studentid, \(int\) \$USER->id\);~\$info->showgrade = \$info->scheduler->uses_grades();~s;
