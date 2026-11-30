# A conflict slot the teacher cannot edit may be force-deleted.
s~if \(!\$this->permissions->can_edit_slot\(\$slot\)\) \{\n                return null;~if (false) \{\n                return null;~s;
