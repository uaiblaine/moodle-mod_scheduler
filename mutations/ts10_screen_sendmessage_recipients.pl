# The message screen lists any posted recipient.
s~\$result->recipients = \$rules->require_message_recipients\(\$recipientids\);~\$result->recipients = array_flip(\$recipientids);~s;
