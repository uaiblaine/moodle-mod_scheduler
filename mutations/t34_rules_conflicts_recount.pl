# A conflict slot booked since the check is still force-deleted.
s~if \(\$DB->count_records\('scheduler_appointment', \['slotid' => \$slot->id\]\) !== 0\) \{~if (false) \{~s;
