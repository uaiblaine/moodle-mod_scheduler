# The appointment details print the grade row whenever the scheduler is graded.
s~if \(\$ai->showgrade\) \{~if (\$ai->scheduler->uses_grades()) {~s;
