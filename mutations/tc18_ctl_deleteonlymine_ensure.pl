# deleteonlymine runs for a user who may not edit own slots.
s~(case 'deleteonlymine':\n)            \$permissions->ensure\(\$permissions->can_edit_own_slots\(\)\);\n~$1~s;
