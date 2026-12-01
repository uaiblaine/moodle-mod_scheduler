# The appointment form copies the confidential teacher note's files into a draft area for a reader who may not edit them.
s~if \(\$scheduler->uses_teachernotes\(\) && \$caneditnotes\) \{~if (\$scheduler->uses_teachernotes()) {~s;
