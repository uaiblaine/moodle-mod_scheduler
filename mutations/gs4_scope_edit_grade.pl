# editallgrades grades every appointment, whatever its teacher's group.
s~(\$this->has_any_capability\(\['manageallappointments', 'editallgrades'\]\))\n            && \$this->slot_in_scope\(\$app->get_slot\(\)\)~$1~s;
