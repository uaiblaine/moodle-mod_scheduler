# appointment::delete() does not call the files helper.
s~\n        if \(\$appid\) \{\n            \\mod_scheduler\\local\\appointment_files::delete_for_appointment\(\$this->get_scheduler\(\)->get_context\(\)->id, \$appid\);\n        \}\n~\n~s;
