# The purge deletes the row but not through the model (files, groups, events stay).
s~\n        \$slot->delete\(\);\n    \}\n\}\n~\n        \$DB->delete_records('scheduler_slots', ['id' => \$slotid]);\n    }\n}\n~s;
