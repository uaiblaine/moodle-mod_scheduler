# The date list prints a hidden grade.
s~\$row\-\>showgrade \= \$activities\[\(int\) \$row\-\>schedulerid\]\-\>rules\-\>can_view_grade\(\$appointment\)\;~\$row->showgrade = true;~s;
