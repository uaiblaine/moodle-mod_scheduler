# The schedule screen opens for a user who may not add slots.
s~(case 'schedule':\n)            \$permissions->ensure\(\$permissions->can_edit_own_slots\(\)\);\n~$1~s;
