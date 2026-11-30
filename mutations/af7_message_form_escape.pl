# Recipient names are put into the form unescaped.
s~\$label = s\(fullname\(\$recipient\)\);~\$label = fullname(\$recipient);~s;
