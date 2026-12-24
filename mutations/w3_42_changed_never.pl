# An appointment changed after it was loaded counts as unchanged.
s~return \$this\-\>stored \=\=\= null \|\| \$this\-\>stored \!\=\= \$this\-\>comparable_fields\(\)\;~return \$this->stored === null;~s;
