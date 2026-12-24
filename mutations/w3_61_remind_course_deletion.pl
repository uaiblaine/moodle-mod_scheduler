# Reminders go out for a course being deleted.
s~                       AND COALESCE\(c\.deletioninprogress\, 0\) \= 0\n~~s;
