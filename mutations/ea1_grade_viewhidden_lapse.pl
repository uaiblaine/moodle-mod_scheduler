# The viewhidden exception reads the raw capability, which a suspended enrolment's role keeps.
s~return \\mod_scheduler\\permission\\permissions_manager::holds\('moodle/grade:viewhidden', \$this->get_context\(\), \$viewerid\);~return has_capability('moodle/grade:viewhidden', \$this->get_context(), \$viewerid);~s;
