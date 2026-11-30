# The HTML body of a message is the editor text as typed.
s{\$message->fullmessagehtml = format_text\(\$rawmessage, \$format, \[.context. => \$scheduler->get_context\(\)\]\);}{\$message->fullmessagehtml = \$rawmessage;}s;
