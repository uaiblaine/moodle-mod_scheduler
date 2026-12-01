# The teacher note files of a booking out of the reader's scope are served to whoever sees the slot.
s~\n                if \(\$app && !\$permissions->appointment_in_scope\(\$app\)\) \{\n                    return false;\n                \}~~s;
