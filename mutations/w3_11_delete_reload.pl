# A deletion works on the slot as it was listed, not as it is under the lock.
s~\$slot \= \$scheduler\-\>get_slot\(\$listed\-\>id\)\;~\$slot = \$listed;~s;
