# Saving a slot writes every event again.
s~if \(array_diff_assoc\(array_map\(\'strval\'\, \(array\) \$eventdata\)\, array_map\(\'strval\'\, \(array\) \$existingdata\)\)\) \{~if (true) {~s;
