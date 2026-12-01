# The slot save stores the posted meeting link as it came.
s~\$slot->meetingurl = \\mod_scheduler\\local\\meeting_url::clean\(\(string\) \(\$data->meetingurl \?\? ''\)\);\n        \$slot->hideuntil~\$slot->meetingurl = \$data->meetingurl;\n        \$slot->hideuntil~s;
