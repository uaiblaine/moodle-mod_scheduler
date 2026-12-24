# The repair overlooks missing events.
s~array_merge\(\$foreign\, \$double\, \$missing\)~array_merge(\$foreign, \$double)~s;
