# deleteslots deletes slots the user may not edit.
s~\n                    \$permissions->ensure\(\$permissions->can_edit_slot\(\$slot\)\);\n                    \$slots\[\] = \$slot;~\n                    \$slots[] = \$slot;~s;
