# Drop the hideuntil term from the availability query.
s{\(s\.hideuntil <= :nowhide\)"}{(s.hideuntil <= :nowhide OR 1 = 1)"}s;
