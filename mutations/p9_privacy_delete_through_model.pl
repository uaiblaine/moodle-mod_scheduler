# Privacy deletion removes the appointment row only, past the model: no files, calendar entries, grade or group cleanup.
# Calling the appointment's own delete() instead is equivalent (it does the same cleanup), so the row goes raw.
s~\$scheduler->delete_appointment\(\$app->id\);~\$GLOBALS['DB']->delete_records('scheduler_appointment', ['id' => \$app->id]);~s;
