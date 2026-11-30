# Restore adopts the group core mapped by name, generated or not.
s~if \(!\\mod_scheduler\\course_group_helper::is_generated_group\(\$data->coursegroupid, \(int\) \$this->get_courseid\(\)\)\) \{~if (false) \{~s;
