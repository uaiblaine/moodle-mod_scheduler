# holds() no longer looks at the enrolment: a role left by a suspended or ended enrolment grants.
s~if \(!\$coursecontext \|\| !self::enrolment_lapsed\(\$coursecontext, \$userid\)\) \{~if (true) \{~s;
