# A deletion does not check the permission again under the lock.
s~if \(\!\$rules\-\>can_edit_slot\(\$slot\) \|\| \(\$onlyunused \&\& \$appointments\)\) \{~if (\$onlyunused && \$appointments) {~s;
