# editallattended marks every appointment, whatever its teacher's group.
s~(\$this->has_any_capability\(\['manageallappointments', 'editallattended'\]\))\n            && \$this->slot_in_scope\(\$app->get_slot\(\)\)~$1~s;
