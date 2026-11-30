# deleteall deletes the slots of teachers outside the user's groups.
s~\$slots = array_filter\(\$scheduler->get_all_slots\(\), fn\(\$slot\) => \$permissions->slot_in_scope\(\$slot\)\);~\$slots = \$scheduler->get_all_slots();~s;
