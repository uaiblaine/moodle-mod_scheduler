# One failing slot aborts the whole purge.
s~(static::purge_unused_slot\(\$scheduler, \$slotid\);\n                \} catch \(\\Throwable \$e\) \{\n)~$1                    throw \$e;\n~s;
