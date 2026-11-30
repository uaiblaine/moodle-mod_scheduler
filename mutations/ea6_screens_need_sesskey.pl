# Every action, the form screens included, asks for the session key.
s~if \(!in_array\(\$action, scheduler_teacher_state_changing_actions\(\), true\)\) \{\n        return null;\n    \}\n    require_sesskey~if (false) {\n        return null;\n    }\n    require_sesskey~s;
