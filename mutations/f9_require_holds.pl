# require_holds() never throws.
s~if \(!self::holds\(\$capability, \$context, \$userid\)\) \{\n            throw~if (false) \{\n            throw~s;
