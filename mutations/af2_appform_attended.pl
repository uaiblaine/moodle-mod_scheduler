# The attended flag is written without can_edit_attended.
s~if \(\$permissions->can_edit_attended\(\$appointment\)\) \{~if (true) \{~s;
