# The schedule screen takes any student id.
s~\$result->student = \$rules->require_schedulable_students\(\[\$studentid\]\)\[\$studentid\];~\$result->student = \\core_user::get_user(\$studentid, '*', MUST_EXIST);~s;
