# A restore marks a group without id number whatever its name.
s~ \|\| !str_ends_with\(\$group->name, ' ' \. \$oldslotid\)~~s;
