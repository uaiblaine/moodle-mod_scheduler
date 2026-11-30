# The export's group columns list every group.
s~(function scheduler_export_groups_in_scope.*?)if \(\$restriction === null\) \{~$1if (true) {~s;
