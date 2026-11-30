# Privacy deletion calls the appointment's own delete, not the scheduler's model path (no events, calendar or group cleanup).
s~\$scheduler->delete_appointment\(\$app->id\);~\$app->delete();~s;
