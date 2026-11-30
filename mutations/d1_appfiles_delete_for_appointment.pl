# Deleting an appointment keeps its student uploads (the area loop is skipped).
s~foreach \(self::AREAS as \$area\) \{\n            \$fs->delete_area_files\(\$contextid, 'mod_scheduler', \$area, \$appointmentid\);~foreach ([] as \$area) \{\n            \$fs->delete_area_files(\$contextid, 'mod_scheduler', \$area, \$appointmentid);~s;
