# A student screen shows every co-booked student.
s~(public function student_visible\(int \$studentid\): bool \{.*?)return \$this->student_in_scope\(\$studentid\);~${1}return true;~s;
