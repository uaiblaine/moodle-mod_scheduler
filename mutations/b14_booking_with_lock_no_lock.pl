# with_lock() runs the callback without the lock (every teacher-side writer goes through it).
s~(callable \$callback\) \{\n)        \$lock = self::get_lock\(\$scheduler\);\n~$1        \$lock = new class \{ public function release\(\) \{\} \};\n~s;
