# The student group menu is built from raw group names.
s{\$groupchoice\[\$group->id\] = format_string\(\$group->name, true, \[.context. => \$context\]\);}{\$groupchoice[\$group->id] = \$group->name;}s;
