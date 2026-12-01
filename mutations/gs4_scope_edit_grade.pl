# editallgrades grades every appointment, whatever its teacher's or student's group.
s~(\$this->has_any_capability\(\['manageallappointments', 'editallgrades'\]\))\n            && \$this->appointment_in_scope\(\$app\)~$1~s;
