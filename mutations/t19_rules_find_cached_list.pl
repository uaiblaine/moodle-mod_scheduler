# find_schedulable_students trusts the memoised list too (memo not filtered by ids).
s~return array_intersect_key\(\$this->students, array_flip\(\$ids\)\);~return \$this->students;~s;
