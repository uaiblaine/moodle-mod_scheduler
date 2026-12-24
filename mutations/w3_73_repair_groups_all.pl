# The repair changes the groups of every slot.
s~s\.visibility \= \:anonymous AND g\.visibility~s.visibility >= :anonymous AND g.visibility~s;
