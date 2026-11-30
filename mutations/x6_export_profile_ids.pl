# Profile fields share an id by their data type.
s~new scheduler_profile_field\('profile_' \. \$id, \$id, \$type\)~new scheduler_profile_field('profile_' . \$type, \$id, \$type)~s;
