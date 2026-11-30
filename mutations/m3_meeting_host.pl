# clean() accepts an address with no host.
s~ \|\|\n            \(string\) parse_url\(\$url, PHP_URL_HOST\) === ''~~s;
