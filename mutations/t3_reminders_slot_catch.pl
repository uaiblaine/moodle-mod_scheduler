# One failing slot stops every later reminder.
s~(\} catch \(\\Throwable \$e\) \{\n)(\s+mtrace\('Scheduler reminder for slot ' \. \$slot->id \. ' failed)~$1                throw \$e;\n$2~s;
