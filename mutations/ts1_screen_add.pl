# The add screens open for a user who may not add slots.
s~(case 'addsession':\n)            \$permissions->ensure\(\$permissions->can_edit_own_slots\(\)\);\n~$1~s;
