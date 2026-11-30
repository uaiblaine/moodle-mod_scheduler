# The user complete report shows the grades whenever the scheduler is graded.
s~\$showgrades = \$scheduler->can_view_grade_of\(\(int\) \$user->id, \(int\) \$USER->id\);~\$showgrades = \$scheduler->uses_grades();~s;
