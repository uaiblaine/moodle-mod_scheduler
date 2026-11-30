# deleteall deletes every slot for a teacher who may edit only their own.
s~(case 'deleteall':\n)            \$permissions->ensure\(\$permissions->can_edit_all_slots\(\)\);\n~$1~s;
