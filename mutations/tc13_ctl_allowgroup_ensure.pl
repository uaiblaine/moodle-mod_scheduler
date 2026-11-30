# allowgroup changes a slot the user may not edit.
s~\n            \$permissions->ensure\(\$permissions->can_edit_slot\(\$slot\)\);\n\n            \$slot->exclusivity = 0;~\n\n            \$slot->exclusivity = 0;~s;
