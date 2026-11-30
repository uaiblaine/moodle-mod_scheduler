# The HTML canvas writes a cell unescaped.
s~\$text = s\(\$page->cells\[\$row\]\[\$col\]\);~\$text = \$page->cells[\$row][\$col];~s;
