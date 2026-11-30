# A slot may be given to any available teacher, whatever their group.
s~return \$this->teachers_in_scope\(\$this->scheduler->get_available_teachers\(\)\);~return \$this->scheduler->get_available_teachers();~s;
