# A booking of the user as student is in scope wherever its slot is.
s~if \(\(int\) \$slot->teacherid === \$userid\) \{~if ((int) \$slot->teacherid === \$userid || (int) \$app->studentid === \$userid) {~s;
