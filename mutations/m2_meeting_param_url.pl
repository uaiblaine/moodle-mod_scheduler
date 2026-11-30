# clean() skips the PARAM_URL round trip.
s~\n            clean_param\(\$url, PARAM_URL\) !== \$url \|\|~~s;
