# An empty group list is read as a list of group objects.
s~if \(is_array\(\$groupids\) && \$groupids && is_object\(reset\(\$groupids\)\)\) \{~if (is_array(\$groupids) && is_object(array_values(\$groupids)[0])) {~s;
