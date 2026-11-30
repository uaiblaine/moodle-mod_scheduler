# The email is shown on viewuseridentity instead of the identity-field rule.
s~in_array\('email', \\core_user\\fields::get_identity_fields\(\$context, false\), true\)~has_capability('moodle/site:viewuseridentity', \$context)~s;
