# A slot already gone stops the deletion of the others.
s~if \(\!\$DB\-\>record_exists\(\'scheduler_slots\'\, \[\'id\' \=\> \$listed\-\>id\]\)\) \{~if (false) {~s;
