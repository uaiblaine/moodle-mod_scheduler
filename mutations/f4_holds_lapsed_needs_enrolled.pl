# Anyone not active is called lapsed, enrolled or not (a category role without enrolment loses its grant).
s~\n            && is_enrolled\(\$context, \$userid, '', false\)\n~\n~s;
