# No grade and the grade 0 count as the same.
s~fn\(\$value\) \=\> \$value \=\=\= null \? null \: ~fn(\$value) => \$value === null ? "0" : ~s;
