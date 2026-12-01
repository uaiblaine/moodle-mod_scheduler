# editallnotes edits the notes of every appointment, whatever its teacher's or student's group.
s~(\$this->has_any_capability\(\['manageallappointments', 'editallnotes'\]\))\n            && \$this->appointment_in_scope\(\$app\)~$1~s;
