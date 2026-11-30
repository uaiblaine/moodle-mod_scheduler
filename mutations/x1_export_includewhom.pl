# includewhom=all is accepted for a teacher who cannot see every slot.
s~\n        \$permissions->ensure\(\$permissions->can_see_all_slots\(\)\);\n        \$request->userid = 0;~\n        \$request->userid = 0;~s;
