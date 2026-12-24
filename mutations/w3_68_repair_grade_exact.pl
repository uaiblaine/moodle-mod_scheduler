# The repair clears every grade below 1.
s~\$DB\-\>set_field\(\'scheduler_appointment\'\, \'grade\'\, null\, \[\'grade\' \=\> \-1\]\)\;~\$DB->set_field('scheduler_appointment', 'grade', null);~s;
