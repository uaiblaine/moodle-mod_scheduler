# Ignore the posted groupids.
s{\n            \$candidates = array_intersect_key\(\$candidates, groups_get_members\(\$groupid, 'u\.id'\)\);\n}{\n}s;
