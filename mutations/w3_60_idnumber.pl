# The grade item gets the course module id as its ID number.
s~\$params\[\'idnumber\'\] \= \$cm\-\>idnumber\;~\$params['idnumber'] = \$cm->id;~s;
