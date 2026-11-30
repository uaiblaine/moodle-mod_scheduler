# Student uploads and appointment notes are readable by anyone who can read the activity (appointment visibility dropped).
s~return \$app && \$permissions->can_see_appointment\(\$app\);~return (bool) \$app;~s;
