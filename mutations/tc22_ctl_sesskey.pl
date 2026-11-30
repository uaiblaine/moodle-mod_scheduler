# The action dispatcher no longer requires the sesskey.
s~(\): void \{\n    global \$CFG, \$DB, \$USER;\n\n)    require_sesskey\(\);\n~$1~s;
