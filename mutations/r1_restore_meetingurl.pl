# Restore keeps a meeting link as stored in the backup.
s~\\mod_scheduler\\local\\meeting_url::clean\(\(string\) \(\$data->meetingurl \?\? ''\)\)~(string) (\$data->meetingurl ?? '')~s;
