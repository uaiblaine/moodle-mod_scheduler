# The edit-slot screen opens a slot the user may not edit.
s~(case 'updateslot':\n            \$result->slot = \$scheduler->get_slot\(required_param\('slotid', PARAM_INT\)\);\n)            \$rules->require_editable_slot\(\$result->slot\);\n~$1~s;
