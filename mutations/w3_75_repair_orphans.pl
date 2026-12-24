# The repair keeps the bookings without a slot.
s~            \$DB\-\>delete_records_select\(\'scheduler_appointment\'\, \$orphaned\)\;\n~~s;
