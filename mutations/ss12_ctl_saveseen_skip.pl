# saveseen refuses a whole slot that holds a booking out of the user's scope instead of skipping it.
s~\n                    if \(!\$permissions->appointment_in_scope\(\$app\)\) \{\n                        continue;\n                    \}~~s;
