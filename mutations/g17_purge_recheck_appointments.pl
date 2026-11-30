# The purge no longer re-checks for a booking made since the query.
s~if \(!\$record \|\| \$DB->record_exists\('scheduler_appointment', \['slotid' => \$slotid\]\)\) \{~if (!\$record) \{~s;
