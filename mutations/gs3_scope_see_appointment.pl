# Every appointment is visible to a holder of canseeotherteachersbooking, whatever its teacher's group.
s~(\$this->has_any_capability\(\['manageallappointments', 'canseeotherteachersbooking'\]\))\n            && \$this->slot_in_scope\(\$app->get_slot\(\)\)~$1~s;
