# Only the student uploads are forced to download.
s{return \$filearea !== .bookinginstructions. \|\| \$requested;}{return \$filearea === q(studentfiles) || \$requested;}s;
