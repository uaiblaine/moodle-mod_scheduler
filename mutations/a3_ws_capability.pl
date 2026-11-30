# Drop the capability check: any enrolled student lists the course's students.
s{\n        \$permissions->ensure\(\$permissions->can_edit_own_slots\(\)\);\n}{\n}s;
