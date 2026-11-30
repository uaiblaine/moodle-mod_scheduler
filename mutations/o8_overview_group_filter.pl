# The overview rows skip the separate-groups filter.
s~return self::filter_rows_by_groups\(\$rows, \$activities, \(int\) \$scheduler->id, \$viewerid, \$activegroup\);~return \$rows;~s;
