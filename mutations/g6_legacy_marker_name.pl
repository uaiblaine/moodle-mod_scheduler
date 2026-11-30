# Every id-less group a slot names is marked, whatever its name.
s~ && str_ends_with\(\$row->name, ' ' \. \$row->slotid\)~~s;
