# Another viewer is shown a hidden grade without moodle/grade:viewhidden.
s~(\n        \$info = \$this->get_gradebook_info\(\$studentid\);)~\n        if (\$studentid !== \$viewerid) {\n            return true;\n        }$1~s;
