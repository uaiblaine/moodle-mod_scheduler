# deleteallunused deletes every teacher's unused slots for a teacher who may edit only their own.
s~(case 'deleteallunused':\n)            \$permissions->ensure\(\$permissions->can_edit_all_slots\(\)\);\n~$1~s;
