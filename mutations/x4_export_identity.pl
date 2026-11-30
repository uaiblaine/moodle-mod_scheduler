# Identity columns follow moodle/site:viewuseridentity instead of the identity fields.
s~\$identity = \\core_user\\fields::get_identity_fields\(\$scheduler->get_context\(\)\);\n        return in_array\(\$this->studfield, \$identity, true\);~return has_capability('moodle/site:viewuseridentity', \$scheduler->get_context());~s;
