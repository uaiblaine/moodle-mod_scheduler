# A lapsed enrolment also drops a grant given at the system level.
s~return has_capability\(\$capability, \\context_system::instance\(\), \$userid\);~return false;~s;
