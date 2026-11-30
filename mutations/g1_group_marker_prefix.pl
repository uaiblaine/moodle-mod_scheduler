# Any group with an id number counts as generated.
s~return is_string\(\$idnumber\) && str_starts_with\(\$idnumber, self::GENERATED_IDNUMBER_PREFIX\);~return is_string(\$idnumber);~s;
