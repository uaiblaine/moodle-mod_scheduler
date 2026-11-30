# The slot form offers every available teacher.
s~\$teachers = rules::for_current_user\(\$this->scheduler\)->get_assignable_teachers\(\);~\$teachers = \$this->scheduler->get_available_teachers();~s;
