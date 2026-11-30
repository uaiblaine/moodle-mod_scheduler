# The permission object reads has_capability directly, bypassing holds().
s~\$hasit = self::holds\(\$fullname, \$this->context, \(int\) \$this->userid\);~\$hasit = has_capability(\$fullname, \$this->context, \$this->userid);~s;
