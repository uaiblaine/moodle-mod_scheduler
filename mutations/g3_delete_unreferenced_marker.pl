# delete_unreferenced_group deletes whatever group the slot named.
s~(function delete_unreferenced_group\(.*?)if \(!self::is_generated_group\(\$groupid, \$courseid\)\) \{~$1if (\$groupid <= 0) \{~s;
