# List every available student, ignoring the teacher's group restriction.
s{rules::for_current_user\(\$scheduler\)->get_schedulable_students\(\)}{\$scheduler->get_available_students()}s;
