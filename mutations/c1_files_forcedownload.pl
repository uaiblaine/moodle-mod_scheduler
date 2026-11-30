# A student upload is served inline when the browser does not ask for a download.
s~return \$filearea === 'studentfiles' \|\| \$requested;~return \$requested;~s;
