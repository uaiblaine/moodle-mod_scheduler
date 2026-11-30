# book() no longer requires the appoint capability through holds.
s~(private static function book_locked\(.*?\{\n        global \$DB;\n\n)        permissions_manager::require_holds\('mod/scheduler:appoint', \$scheduler->get_context\(\), \$userid\);\n~$1~s;
