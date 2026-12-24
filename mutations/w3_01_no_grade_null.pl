# No grade is stored as -1.
s~\$appointment\-\>grade \= \(\$formdata\-\>grade \>\= 0\) \? \$formdata\-\>grade \: null\;~\$appointment->grade = \$formdata->grade;~s;
