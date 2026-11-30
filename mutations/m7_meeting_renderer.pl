# Every renderer sink links the stored value without the rule.
s~\\mod_scheduler\\local\\meeting_url::clean\(\(string\) (\$slot->meetingurl|\$ai->slot->meetingurl)\)~(string) $1~g;
