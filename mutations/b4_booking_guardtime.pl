# Drop the guard-time cutoff from the availability query.
s{\(s\.starttime > :cutofftime\) AND}{(s.starttime > :cutofftime OR 1 = 1) AND}s;
