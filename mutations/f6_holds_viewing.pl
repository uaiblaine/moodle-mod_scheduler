# The is_viewing exemption is dropped from enrolment_lapsed.
s~return !is_viewing\(\$context, \$userid\)\n            && ~return ~s;
