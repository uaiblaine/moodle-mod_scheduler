# The group breakdown filters the slot's teacher by group instead of the student.
s~(public function booked_start_times.*?)self::group_condition\(\$this->visiblegroups, 'a\.studentid'\)~$1self::group_condition(\$this->visiblegroups, 's.teacherid')~s;
