# deleteunused runs for a user who may not edit own slots.
s~(case 'deleteunused':\n)            \$permissions->ensure\(\$permissions->can_edit_own_slots\(\)\);\n~$1~s;
