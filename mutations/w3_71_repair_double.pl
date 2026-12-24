# The repair overlooks double events.
s~array_merge\(\$foreign\, \$double\, \$missing\)~array_merge(\$foreign, \$missing)~s;
