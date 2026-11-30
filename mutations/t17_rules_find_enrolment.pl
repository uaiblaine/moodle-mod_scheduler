# find_schedulable_students accepts suspended enrolments.
s~get_enrolled_sql\(\$this->scheduler->get_context\(\), 'mod/scheduler:appoint', 0, true\)~get_enrolled_sql(\$this->scheduler->get_context(), 'mod/scheduler:appoint', 0, false)~s;
