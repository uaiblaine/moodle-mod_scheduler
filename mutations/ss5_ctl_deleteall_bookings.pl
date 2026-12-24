# deleteall tells about a slot that holds a booking out of the user's scope.
s~return array_filter\(\$slots\, fn\(\$slot\) \=\> \$permissions\-\>all_appointments_in_scope\(\$slot\)\)\;~return \$slots;~s;
