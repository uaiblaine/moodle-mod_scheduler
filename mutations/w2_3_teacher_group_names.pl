# The teacher view prints group names unescaped.
s{\$groupnames\[\] = format_string\(\$group->name, true, \[.context. => \$context\]\);}{\$groupnames[] = \$group->name;}s;
