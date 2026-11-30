# A hidden grade is shown to a student without moodle/grade:viewhidden.
s~return has_capability\('moodle/grade:viewhidden', \$this->get_context\(\), \$viewerid\);~return true;~s;
