# The student group menu is built on the action URL.
s{(\$select = \$output->single_select\(\n\s+)\$viewurl,}{\$1\$actionurl,}s;
