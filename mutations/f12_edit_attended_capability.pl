# can_edit_attended: the slot's teacher needs no manage or attend any more.
s~(function can_edit_attended\(.*?\n        \} else \{\n            return )\$this->has_any_capability\(\['manage', 'attend'\]\) && ~$1~s;
