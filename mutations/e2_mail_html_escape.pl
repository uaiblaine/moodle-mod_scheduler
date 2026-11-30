# Put plain-text values into the HTML body unescaped.
s{\$format === 'html' \? s\(\$value\) : \$value}{\$value}s;
