# deleteslot goes on with a slot the user may not edit.
s~            \$permissions\-\>ensure\(\$permissions\-\>can_edit_slot\(\$slot\)\)\;\n            return \[\$slot\]\;~            return [\$slot];~s;
