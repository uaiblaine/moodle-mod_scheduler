# The teacher's export carries every student's appointment of their slots (own-appointment join arm dropped).
s~AND \(t\.teacherid = :userid1 OR a\.studentid = :userid2\)~AND (t.teacherid = :userid1 OR a.studentid = :userid2 OR 1 = 1)~s;
