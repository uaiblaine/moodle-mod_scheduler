# The HTML canvas writes the title unescaped.
s~html_writer::tag\('h1', s\(\$this->title\)\)~html_writer::tag('h1', \$this->title)~s;
