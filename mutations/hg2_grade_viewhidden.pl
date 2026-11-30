# A hidden grade is shown to a student without moodle/grade:viewhidden.
s~return \\mod_scheduler\\permission\\permissions_manager::holds\('moodle/grade:viewhidden', \$this->get_context\(\), \$viewerid\);~return true;~s;
