# The HTML canvas writes a page title unescaped.
s~html_writer::tag\('h2', s\(\$page->title\)\)~html_writer::tag('h2', \$page->title)~s;
