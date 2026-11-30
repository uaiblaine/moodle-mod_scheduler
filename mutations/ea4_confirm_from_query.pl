# A confirm flag in the query string of a link confirms.
s~return !empty\(\$_POST\['confirm'\]\) && \(int\) \$_POST\['confirm'\] === 1;~return !empty(\$_REQUEST['confirm']) && (int) \$_REQUEST['confirm'] === 1;~s;
