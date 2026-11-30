# The OR arm is unbracketed: a teacher's arm escapes the approved contexts.
s~\n                AND \(t\.teacherid = :userid3 OR a\.id IS NOT NULL\)~\n                AND t.teacherid = :userid3 OR a.id IS NOT NULL~s;
