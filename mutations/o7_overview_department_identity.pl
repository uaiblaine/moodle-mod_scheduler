# The department column ignores the identity-field rule.
s~'showdepartment' => in_array\('department', \$identity, true\),~'showdepartment' => true,~s;
