# Anyone may add slots.
s~(function require_can_add_slots\(\): void \{\n)        \$this->permissions->ensure\(\$this->permissions->can_edit_own_slots\(\)\);\n~$1~s;
