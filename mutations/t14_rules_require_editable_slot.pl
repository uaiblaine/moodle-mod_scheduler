# require_editable_slot no longer refuses.
s~(function require_editable_slot\(slot \$slot\): void \{\n)        \$this->permissions->ensure\(\$this->can_edit_slot\(\$slot\)\);\n~$1~s;
