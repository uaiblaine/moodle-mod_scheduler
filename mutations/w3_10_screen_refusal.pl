# The screen lets the refusal of a changed slot through.
s~catch \(\\mod_scheduler\\local\\teacher\\slot_changed_exception \$e\)~catch (\\coding_exception \$e)~s;
