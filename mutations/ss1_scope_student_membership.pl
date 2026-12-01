# A booking in a slot of the user's scope is in scope whatever its student's group.
s~return \$this->slot_in_scope\(\$slot\) && \$this->student_in_scope\(\(int\) \$app->studentid\);~return \$this->slot_in_scope(\$slot);~s;
