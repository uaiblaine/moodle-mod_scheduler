# The appointment form copies the appointment note's files into a draft area for a reader who may not edit them.
s~if \(\$scheduler->uses_appointmentnotes\(\) && \$caneditnotes\) \{~if (\$scheduler->uses_appointmentnotes()) {~s;
