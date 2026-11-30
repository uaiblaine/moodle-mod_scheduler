# Teacher notes are readable by anyone who may read the activity.
s~return \$app && \$permissions->teacher_can_see_slot\(\$slot\);~return (bool) \$app;~s;
