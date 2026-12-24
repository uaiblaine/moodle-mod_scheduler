# The reminder date is counted in seconds.
s~\$slot\-\>emaildate \= make_timestamp\(\$eventdate\[\'year\'\]\, \$eventdate\[\'mon\'\]\, \$eventdate\[\'mday\'\] \- \$daysbefore\, 0\, 0\)\;~\$slot->emaildate = make_timestamp(\$eventdate['year'], \$eventdate['mon'], \$eventdate['mday'], 0, 0) - \$daysbefore * DAYSECS;~s;
