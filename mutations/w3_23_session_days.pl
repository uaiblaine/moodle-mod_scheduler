# The days of a session are 24 hours apart.
s~usergetdate\(make_timestamp\(\$first\[\'year\'\]\, \$first\[\'mon\'\]\, \$first\[\'mday\'\] \+ \$d\, 12\)\)~usergetdate(\$rangestart + \$d * DAYSECS)~s;
