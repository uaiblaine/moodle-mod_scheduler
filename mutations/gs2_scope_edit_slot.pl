# manageallappointments edits every slot, whatever its teacher's group.
s~if \(\$this->has_capability\('manageallappointments'\) && \$this->slot_in_scope\(\$slot\)\) \{~if (\$this->has_capability('manageallappointments')) {~s;
