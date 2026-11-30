# A group still named by another slot is deleted with the first.
s~\n        if \(\$DB->record_exists\('scheduler_slots', \['coursegroupid' => \$groupid\]\)\) \{\n            return false;\n        \}\n~\n~s;
