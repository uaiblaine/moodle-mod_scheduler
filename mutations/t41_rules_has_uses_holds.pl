# The rules read has_capability directly (lapsed enrolments pass).
s~return permissions_manager::holds\(\$capability, \$this->scheduler->get_context\(\), \$this->userid\);~return has_capability(\$capability, \$this->scheduler->get_context(), \$this->userid);~s;
