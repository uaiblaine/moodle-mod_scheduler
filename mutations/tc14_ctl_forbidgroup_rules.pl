# forbidgroup skips the editable and booking-count rules.
s~\n                rules::for_current_user\(\$scheduler\)->require_forbidgroup_allowed\(\$slot\);~~s;
