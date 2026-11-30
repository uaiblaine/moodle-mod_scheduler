# The group scheduling table prints group names unescaped.
s{\$name = format_string\(\$group->name, true, \[.context. => \$context\]\);}{\$name = \$group->name;}s;
