# A slot id of 0 stops matching nothing: the filter is applied only for a truthy id.
s{if \(\$slotid !== null\) \{\n            \$wherecond}{if (\$slotid) \{\n            \$wherecond}s;
