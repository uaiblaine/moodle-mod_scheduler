# Slot notes no longer need appoint (held) for the non-staff path.
s~return \\mod_scheduler\\permission\\permissions_manager::holds\('mod/scheduler:appoint', \$context, \$userid\)\n        && ~return ~s;
