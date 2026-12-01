# A booking of a student of the user's groups is in scope in the slot of a teacher outside them.
s~return \$this->slot_in_scope\(\$slot\) && \$this->student_in_scope\(\(int\) \$app->studentid\);~return \$this->student_in_scope((int) \$app->studentid);~s;
