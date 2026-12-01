# The attendance form posts no session key in its body.
s~\n                \$o \.= html_writer::empty_tag\('input', \['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey\(\)\]\);~~s;
