# The group schedule screen's chosen slot need not be editable.
s~(case 'schedulegroup':.*?if \(\$subaction === 'dochooseslot'\) \{\n                \$result->slot = \$scheduler->get_slot\(required_param\('slotid', PARAM_INT\)\);\n)                \$rules->require_editable_slot\(\$result->slot\);\n~$1~s;
