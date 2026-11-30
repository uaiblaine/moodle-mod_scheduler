# The uses-studentfiles / appointment-notes setting no longer gates the area.
s~if \(!\$used\) \{\n                    return false;\n                \}~if (false) {\n                    return false;\n                }~s;
