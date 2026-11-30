# markasseennow creates an attended appointment for a user who may not add slots.
s~(case 'markasseennow':\n)            \$permissions->ensure\(\$permissions->can_edit_own_slots\(\)\);\n~$1~s;
