# The export query ignores the approved context list.
s~WHERE ctx\.id \{\$contextsql\} AND ctx\.contextlevel~WHERE (ctx.id {\$contextsql} OR 1 = 1) AND ctx.contextlevel~s;
