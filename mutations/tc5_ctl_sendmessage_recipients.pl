# dosendmessage sends to any posted id.
s~\$recipients = rules::for_current_user\(\$scheduler\)->require_message_recipients\(\$recipientids\);~\$recipients = array_flip(\$recipientids);~s;
