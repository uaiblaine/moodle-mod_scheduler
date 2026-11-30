# An appointment file filed under another activity's context is no longer an orphan.
s~\n                   AND \(ctx\.id IS NULL OR ctx\.id <> f\.contextid\)"~\n                   AND ctx.id IS NULL"~s;
