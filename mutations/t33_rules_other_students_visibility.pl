# Slot visibility is ignored when showing other students.
s~return \$slot->visibility == SCHEDULER_VISIBILITY_ALL\n            \|\| \(\$slot->visibility == SCHEDULER_VISIBILITY_SLOT && \(int\) \$app->studentid === \$this->userid\);~return true;~s;
