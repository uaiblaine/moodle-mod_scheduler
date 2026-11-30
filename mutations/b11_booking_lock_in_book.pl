# book() runs without the lock.
s~(\): string \{\n)        \$lock = self::get_lock\(\$scheduler\);\n(        try \{\n            \[\$errormessage)~$1        \$lock = new class \{ public function release\(\) \{\} \};\n$2~s;
