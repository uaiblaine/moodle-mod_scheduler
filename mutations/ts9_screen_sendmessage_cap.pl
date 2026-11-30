# The message screen opens for a user who may not add slots.
s~(case 'sendmessage':\n)            \$permissions->ensure\(\$permissions->can_edit_own_slots\(\)\);\n~$1~s;
