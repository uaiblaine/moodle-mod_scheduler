# holds_any() answers from has_capability, skipping the lapse check.
s~if \(self::holds\(\$capability, \$context, \$userid\)\) \{\n                return true;~if (has_capability(\$capability, \$context, \$userid)) \{\n                return true;~s;
