# Drop the capacity re-read under the lock.
s~if \(\$remaining \>\= 0 \&\& \$remaining \< count\(\$userstobook\)\) \{~if (false) {~s;
