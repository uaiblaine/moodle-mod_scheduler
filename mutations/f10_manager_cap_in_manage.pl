# The manager's create-instance guard reads has_capability instead of holds().
s~if \(!\\mod_scheduler\\permission\\permissions_manager::holds\('mod/scheduler:manage', \$this->context, \(int\) \$USER->id\)\) \{~if (!has_capability('mod/scheduler:manage', \$this->context)) \{~s;
