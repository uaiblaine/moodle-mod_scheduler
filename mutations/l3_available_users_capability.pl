# The available users of a group list are those holding appoint, whatever capability was asked.
s~(get_enrolled_users\(\n                    \$this->get_context\(\),\n                    )\$capability,~$1'mod/scheduler:appoint',~s;
