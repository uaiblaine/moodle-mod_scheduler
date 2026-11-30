# cancel() no longer requires the appoint capability.
s~(private static function cancel_locked\(.*?\{\n)        permissions_manager::require_holds\('mod/scheduler:appoint', \$scheduler->get_context\(\), \$userid\);\n~$1~s;
