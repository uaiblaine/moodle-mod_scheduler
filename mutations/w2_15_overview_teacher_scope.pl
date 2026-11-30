# A posted teacher out of scope is accepted by the overview.
s{if \(\$teacherid && !\(new scheduler_permissions\(\$context, \(int\) \$USER->id\)\)->teacher_in_scope\(\$teacherid\)\) \{}{if (false) \{}s;
