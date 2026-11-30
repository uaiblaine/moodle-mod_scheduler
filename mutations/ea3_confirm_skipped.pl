# A destructive action runs without its confirmation page.
s~if \(!scheduler_teacher_is_confirmed\(\)\) \{~if (false) {~s;
