# update_booking() runs without the lock.
s~(\): void \{\n)        \$lock = self::get_lock\(\$scheduler\);\n(        try \{\n            \[, \$appointment\])~$1        \$lock = new class \{ public function release\(\) \{\} \};\n$2~s;
