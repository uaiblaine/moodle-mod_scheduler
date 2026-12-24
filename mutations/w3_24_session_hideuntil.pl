# "Display from" is counted in seconds.
s~\$slot\-\>hideuntil \= make_timestamp\(\$eventdate\[\'year\'\]\, \$eventdate\[\'mon\'\]\, \$eventdate\[\'mday\'\] \- \$daysbefore\, 6\, 0\)\;~\$slot->hideuntil = make_timestamp(\$eventdate['year'], \$eventdate['mon'], \$eventdate['mday'], 6, 0) - \$daysbefore * DAYSECS;~s;
