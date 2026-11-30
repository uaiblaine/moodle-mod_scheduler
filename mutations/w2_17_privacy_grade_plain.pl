# The privacy export writes the grade as HTML.
s{html_entity_decode\(\s+strip_tags\(\(string\) (self::\$renderer->format_grade\(\$scheduler, \$record->grade\))\),\s+ENT_QUOTES \| ENT_HTML5,\s+.UTF-8.\s+\)}{$1}s;
