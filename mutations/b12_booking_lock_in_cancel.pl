# cancel() runs without the lock.
s~(array \{\n)        \$lock = self::get_lock\(\$scheduler\);\n(        try \{\n            \[\$slot, \$cancelled)~$1        \$lock = new class \{ public function release\(\) \{\} \};\n$2~s;
