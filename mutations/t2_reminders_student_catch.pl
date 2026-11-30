# One failing student stops the reminders of the rest.
s~(\} catch \(\\Throwable \$e\) \{\n)(\s+mtrace\('Scheduler reminder for slot ' \. \$slot->id \. ', student ')~$1                        throw \$e;\n$2~s;
