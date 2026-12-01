# Every appointment is visible to a holder of canseeotherteachersbooking, whatever its teacher's or student's group.
s~(\$this->has_any_capability\(\['manageallappointments', 'canseeotherteachersbooking'\]\))\n            && \$this->appointment_in_scope\(\$app\)~$1~s;
