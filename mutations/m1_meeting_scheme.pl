# clean() accepts any scheme (javascript:, data:).
s#\n            !preg_match\('~\^https\?://~i', \$url\) \|\|##s;
