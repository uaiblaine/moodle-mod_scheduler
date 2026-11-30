# The note areas, written by non-editing teachers without RISK_XSS, are served inline again.
s~return \$filearea !== 'bookinginstructions' \|\| \$requested;~return \$filearea === 'studentfiles' || \$requested;~s;
